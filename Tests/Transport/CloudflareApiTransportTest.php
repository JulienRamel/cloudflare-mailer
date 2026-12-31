<?php

/*
 * This file is part of the Cloudflare Mailer package.
 *
 * (c) Julien Ramel <julien@ramel.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JulienRamel\CloudflareMailer\Tests\Transport;

use JulienRamel\CloudflareMailer\Event\CloudflareBounceEvent;
use JulienRamel\CloudflareMailer\Transport\CloudflareApiTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class CloudflareApiTransportTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('toStringProvider')]
    public function testToString(CloudflareApiTransport $transport, string $expected): void
    {
        self::assertSame($expected, (string) $transport);
    }

    public static function toStringProvider(): \Generator
    {
        yield 'default host' => [
            new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN'),
            'cloudflare+api://ACCOUNT_ID@api.cloudflare.com',
        ];

        yield 'custom host' => [
            (new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN'))->setHost('example.com'),
            'cloudflare+api://ACCOUNT_ID@example.com',
        ];

        yield 'custom host and port' => [
            (new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN'))->setHost('example.com')->setPort(8080),
            'cloudflare+api://ACCOUNT_ID@example.com:8080',
        ];
    }

    public function testSendSuccessfulEmail(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            self::assertSame('POST', $method);
            self::assertSame('https://api.cloudflare.com/client/v4/accounts/ACCOUNT_ID/email/sending/send_raw', $url);
            self::assertStringContainsString('Authorization: Bearer API_TOKEN', implode("\n", $options['headers'] ?? $options['request_headers'] ?? []));

            $body = json_decode($options['body'], true);
            self::assertSame('fabien@symfony.com', $body['from'], 'from must be the plain envelope-sender address (no display name)');
            self::assertSame(['tony@avengers.com'], $body['recipients']);
            self::assertStringContainsString('Subject: Hello!', $body['mime_message']);
            self::assertStringContainsString('Hello there!', $body['mime_message']);
            self::assertStringContainsString('<h1>Hello!</h1>', $body['mime_message']);
            self::assertStringContainsString('From: Fabien Potencier <fabien@symfony.com>', $body['mime_message']);
            self::assertStringContainsString('To: Tony Stark <tony@avengers.com>', $body['mime_message']);

            return $this->successResponse(['tony@avengers.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from(new Address('fabien@symfony.com', 'Fabien Potencier'))
            ->to(new Address('tony@avengers.com', 'Tony Stark'))
            ->subject('Hello!')
            ->text('Hello there!')
            ->html('<h1>Hello!</h1>');

        $sentMessage = $transport->send($email);

        self::assertNotNull($sentMessage);
        self::assertStringContainsString('tony@avengers.com', $sentMessage->getDebug());
    }

    public function testRecipientsCombineToCcAndBccForTheSmtpEnvelope(): void
    {
        // Bcc must reach the envelope recipients list but must NOT leak into the mime_message body.
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            self::assertSame(
                ['to@example.com', 'cc@example.com', 'bcc@example.com'],
                $body['recipients'],
            );
            self::assertStringContainsString('To: to@example.com', $body['mime_message']);
            self::assertStringContainsString('Cc: cc@example.com', $body['mime_message']);
            self::assertStringNotContainsString('bcc@example.com', $body['mime_message'], 'Bcc must not be visible in the raw MIME message');

            return $this->successResponse(['to@example.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->subject('Test')
            ->text('Body');

        $transport->send($email);
    }

    public function testReturnPathIsUsedAsEnvelopeSender(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            self::assertSame('bounce@example.com', $body['from']);
            self::assertStringContainsString('From: Shop <shop@example.com>', $body['mime_message']);

            return $this->successResponse(['to@example.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $transport->send((new Email())
            ->from(new Address('shop@example.com', 'Shop'))
            ->returnPath('bounce@example.com')
            ->to('to@example.com')
            ->text('Body'));
    }

    public function testReplyToHeaderIsPresentInMimeMessage(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            self::assertArrayNotHasKey('reply_to', $body, 'send_raw has no dedicated reply_to field, it is a MIME header');
            self::assertStringContainsString('Reply-To: reply@example.com', $body['mime_message']);

            return $this->successResponse(['to@example.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->replyTo('reply@example.com')
            ->subject('Test')
            ->text('Body');

        $transport->send($email);
    }

    public function testAttachmentIsPresentInMimeMessage(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            self::assertStringContainsString('filename=invoice.pdf', $body['mime_message']);
            self::assertStringContainsString('Content-Type: application/pdf', $body['mime_message']);
            self::assertStringContainsString('attachment', $body['mime_message']);

            return $this->successResponse(['to@example.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Invoice')
            ->text('See attached')
            ->addPart(new DataPart('%PDF-1.4 content', 'invoice.pdf', 'application/pdf'));

        $transport->send($email);
    }

    public function testCustomHeadersArePresentInMimeMessage(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            self::assertArrayNotHasKey('headers', $body, 'send_raw has no dedicated headers field, they are already part of the MIME message');
            self::assertStringContainsString('In-Reply-To: <original@example.com>', $body['mime_message']);
            self::assertStringContainsString('X-Campaign-ID: campaign-123', $body['mime_message']);

            return $this->successResponse(['to@example.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Thread reply')
            ->text('Body');

        $email->getHeaders()
            ->addTextHeader('In-Reply-To', '<original@example.com>')
            ->addTextHeader('X-Campaign-ID', 'campaign-123');

        $transport->send($email);
    }

    public function testSendThrowsOnApiError(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse(
            ['success' => false, 'errors' => [['message' => 'Invalid API token']], 'messages' => [], 'result' => null],
            ['http_code' => 401],
        ));

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'INVALID_TOKEN', $client);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Invalid API token');

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Test')
            ->text('Body');

        $transport->send($email);
    }

    public function testSendThrowsWhenTooManyRecipients(): void
    {
        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', new MockHttpClient());

        $email = (new Email())->from('from@example.com')->subject('Test')->text('Body');
        for ($i = 1; $i <= 51; ++$i) {
            $email->addTo("user{$i}@example.com");
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('50');

        $transport->send($email);
    }

    public function testTotalBounceDispatchesEventAndReturnsMessage(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'success' => true,
            'errors' => [],
            'messages' => [],
            'result' => ['delivered' => [], 'permanent_bounces' => ['ghost@nonexistent.tld'], 'queued' => []],
        ]));

        $bounceEvent = null;
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::any())
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use (&$bounceEvent) {
                if ($event instanceof CloudflareBounceEvent) {
                    $bounceEvent = $event;
                }

                return $event;
            });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client, $dispatcher);

        $email = (new Email())
            ->from('from@example.com')
            ->to('ghost@nonexistent.tld')
            ->subject('Test')
            ->text('Body');

        // A total bounce is a business failure, not a transport failure.
        // No exception is thrown — the application handles it via the event.
        $sentMessage = $transport->send($email);

        self::assertNotNull($sentMessage);
        self::assertNotNull($bounceEvent, 'CloudflareBounceEvent must be dispatched even when all recipients bounce.');
        self::assertSame(['ghost@nonexistent.tld'], $bounceEvent->getBouncedAddresses());
    }

    public function testPartialBounceDispatchesEventAndDoesNotThrow(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'success' => true,
            'errors' => [],
            'messages' => [],
            'result' => [
                'delivered' => ['valid@example.com'],
                'permanent_bounces' => ['ghost@nonexistent.tld'],
                'queued' => [],
            ],
        ]));

        $bounceEvent = null;
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::any())
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use (&$bounceEvent) {
                if ($event instanceof CloudflareBounceEvent) {
                    $bounceEvent = $event;
                }

                return $event;
            });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client, $dispatcher);

        $email = (new Email())
            ->from('from@example.com')
            ->to('valid@example.com', 'ghost@nonexistent.tld')
            ->subject('Test')
            ->text('Body');

        $sentMessage = $transport->send($email);

        self::assertNotNull($sentMessage);
        self::assertNotNull($bounceEvent, 'CloudflareBounceEvent must have been dispatched for partial bounces.');
        self::assertSame(['ghost@nonexistent.tld'], $bounceEvent->getBouncedAddresses());
        self::assertSame($sentMessage, $bounceEvent->getSentMessage());
    }

    public function testInlineImageCidMatchesBetweenAttachmentAndHtml(): void
    {
        // Symfony rewrites cid: references in the HTML to match the actual DataPart Content-ID
        // (Email::prepareParts()) before the message is ever serialized to raw MIME, so the
        // Cloudflare CID-sanitization workaround needed for the structured JSON API is unnecessary here.
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);
            $mime = $body['mime_message'];

            self::assertMatchesRegularExpression('/Content-ID:\s*<([^>]+)>/', $mime, 'Content-ID header must be present');
            preg_match('/Content-ID:\s*<([^>]+)>/', $mime, $matches);
            $cid = $matches[1];

            self::assertStringContainsString('cid:'.$cid, $mime, 'HTML cid: reference must match the actual Content-ID');
            self::assertStringNotContainsString('cid:@images/logo.png', $mime, 'Original resource-path style reference must have been rewritten');

            return $this->successResponse(['to@example.com']);
        });

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $image = new DataPart('fake-png-content', '@images/logo.png', 'image/png', 'base64');
        $image->asInline();

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Inline image test')
            ->html('<img src="cid:@images/logo.png" alt="logo">')
            ->addPart($image);

        $transport->send($email);
    }

    public function testSendQueued(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'success' => true,
            'errors' => [],
            'messages' => [],
            'result' => ['delivered' => [], 'permanent_bounces' => [], 'queued' => ['to@example.com']],
        ]));

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Test')
            ->text('Body');

        $sentMessage = $transport->send($email);

        self::assertNotNull($sentMessage);
        self::assertStringContainsString('to@example.com', $sentMessage->getDebug());
    }

    public function testMessageIdFromApiResponseIsUsedAsTransportMessageId(): void
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse([
            'success' => true,
            'errors' => [],
            'messages' => [],
            'result' => [
                'delivered' => ['to@example.com'],
                'permanent_bounces' => [],
                'queued' => [],
                'message_id' => '<aB3xK9mP2qR5sT8uV0wX1yZ4cD6fG7hJ9kL0@example.com>',
            ],
        ]));

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Test')
            ->text('Body');

        $sentMessage = $transport->send($email);

        self::assertSame('<aB3xK9mP2qR5sT8uV0wX1yZ4cD6fG7hJ9kL0@example.com>', $sentMessage->getMessageId());
        self::assertStringContainsString('Message ID: <aB3xK9mP2qR5sT8uV0wX1yZ4cD6fG7hJ9kL0@example.com>', $sentMessage->getDebug());
    }

    public function testMissingMessageIdInApiResponseKeepsSymfonyGeneratedMessageId(): void
    {
        $client = new MockHttpClient(fn () => $this->successResponse(['to@example.com']));

        $transport = new CloudflareApiTransport('ACCOUNT_ID', 'API_TOKEN', $client);

        $email = (new Email())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Test')
            ->text('Body');

        $sentMessage = $transport->send($email);

        self::assertNotSame('', $sentMessage->getMessageId());
        self::assertStringContainsString('Message ID: none', $sentMessage->getDebug());
    }

    private function successResponse(array $delivered = [], array $bounces = [], array $queued = []): JsonMockResponse
    {
        return new JsonMockResponse([
            'success' => true,
            'errors' => [],
            'messages' => [],
            'result' => [
                'delivered' => $delivered,
                'permanent_bounces' => $bounces,
                'queued' => $queued,
            ],
        ]);
    }
}
