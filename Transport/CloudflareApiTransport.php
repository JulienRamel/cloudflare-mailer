<?php

/*
 * This file is part of the Cloudflare Mailer package.
 *
 * (c) Julien Ramel <julien@ramel.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JulienRamel\CloudflareMailer\Transport;

use JulienRamel\CloudflareMailer\Event\CloudflareBounceEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends emails via the Cloudflare Email Service REST API.
 *
 * DSN format: cloudflare+api://ACCOUNT_ID:API_TOKEN@default
 *
 * @see https://developers.cloudflare.com/email-service/api/send-emails/rest-api/
 *
 * @author Julien Ramel <julien@ramel.io>
 */
final class CloudflareApiTransport extends AbstractApiTransport
{
    private const API_HOST = 'api.cloudflare.com';

    /**
     * The Cloudflare API enforces a combined limit of 50 recipients across to, cc, and bcc.
     */
    private const MAX_RECIPIENTS = 50;

    /**
     * AbstractTransport::$dispatcher is private, so we store our own reference
     * to be able to dispatch bounce events from doSendApi().
     */
    private readonly ?EventDispatcherInterface $eventDispatcher;

    public function __construct(
        #[\SensitiveParameter] private readonly string $accountId,
        #[\SensitiveParameter] private readonly string $apiToken,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
        $this->eventDispatcher = $dispatcher;
    }

    public function __toString(): string
    {
        return \sprintf('cloudflare+api://%s@%s', $this->accountId, $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        // AbstractHttpTransport always initializes $client via HttpClient::create() when null is passed.
        $client = $this->client ?? throw new \LogicException('HTTP client is not initialized.');

        $payload = $this->buildPayload($sentMessage, $envelope);

        $response = $client->request('POST', \sprintf(
            'https://%s/client/v4/accounts/%s/email/sending/send_raw',
            $this->getEndpoint(),
            rawurlencode($this->accountId),
        ), [
            'json' => $payload,
            'headers' => [
                'Authorization' => 'Bearer '.$this->apiToken,
            ],
        ]);

        $statusCode = 0;

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (code %d).', $statusCode), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the Cloudflare Email API.', $response, 0, $e);
        }

        if (200 !== $statusCode || !($result['success'] ?? false)) {
            $errors = implode(', ', array_map(
                static fn (array $e) => $e['message'] ?? 'unknown error',
                $result['errors'] ?? [],
            ));

            throw new HttpTransportException(\sprintf('Unable to send an email: %s (code %d).', $errors ?: 'unknown error', $statusCode), $response);
        }

        $sendResult = $result['result'] ?? [];
        $permanentBounces = $sendResult['permanent_bounces'] ?? [];
        $delivered = $sendResult['delivered'] ?? [];
        $queued = $sendResult['queued'] ?? [];
        $messageId = $sendResult['message_id'] ?? null;

        if (null !== $messageId && '' !== $messageId) {
            $sentMessage->setMessageId($messageId);
        }

        $sentMessage->appendDebug(\sprintf(
            "Cloudflare Email result:\n  Message ID: %s\n  Delivered: %s\n  Queued: %s\n  Permanent bounces: %s",
            $messageId ?: 'none',
            implode(', ', $delivered) ?: 'none',
            implode(', ', $queued) ?: 'none',
            implode(', ', $permanentBounces) ?: 'none',
        ));

        if ([] !== $permanentBounces) {
            $this->eventDispatcher?->dispatch(new CloudflareBounceEvent($permanentBounces, $sentMessage));
        }

        return $response;
    }

    /**
     * Builds the payload for the send_raw endpoint. The full MIME message (headers, body,
     * attachments, inline images) is generated by Symfony itself via SentMessage::toString(),
     * which already strips Bcc and correctly matches cid: references to each part's Content-ID.
     * Only the SMTP envelope (bounce-routing sender + recipient list) is passed separately.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(SentMessage $sentMessage, Envelope $envelope): array
    {
        $recipients = $envelope->getRecipients();
        $totalRecipients = \count($recipients);
        if ($totalRecipients > self::MAX_RECIPIENTS) {
            throw new InvalidArgumentException(\sprintf('Cloudflare Email API does not support more than %d recipients (to + cc + bcc combined); got %d.', self::MAX_RECIPIENTS, $totalRecipients));
        }

        return [
            // Not $envelope: since Symfony 7.4.28, 8.1.16 and 8.2.3, API transports receive an envelope whose
            // sender is the From address instead of the Return-Path, but send_raw expects the SMTP envelope sender.
            'from' => $sentMessage->getEnvelope()->getSender()->getEncodedAddress(),
            'recipients' => array_values(array_map(
                static fn (Address $a) => $a->getEncodedAddress(),
                $recipients,
            )),
            'mime_message' => $sentMessage->toString(),
        ];
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: self::API_HOST).($this->port ? ':'.$this->port : '');
    }
}
