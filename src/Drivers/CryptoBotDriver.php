<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Drivers;

use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\DTO\PaymentResponse;
use Nuklon\PaymentGateway\DTO\WebhookPayload;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class CryptoBotDriver extends AbstractJsonDriver
{
    public function __construct(
        private string $apiToken,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        private string $baseUrl = 'https://crypt.bot',
    ) {
        parent::__construct($httpClient, $requestFactory, $streamFactory);
    }

    public function create(CreatePaymentRequest $request): PaymentResponse
    {
        $payload = [
            'asset' => strtoupper($request->currency),
            'amount' => (string) $request->amount,
            'description' => $request->description,
            'payload' => $request->orderId,
        ];

        if ($request->returnUrl !== null) {
            $payload['paid_btn_name'] = 'callback';
            $payload['paid_btn_url'] = $request->returnUrl;
        }

        $response = $this->sendJson(
            method: 'POST',
            url: rtrim($this->baseUrl, '/') . '/createInvoice',
            payload: $payload,
            headers: ['Crypto-Pay-API-Token' => $this->apiToken],
        );

        if (($response['ok'] ?? false) !== true || !isset($response['result'])) {
            throw new PaymentException('CryptoBot API error: ' . json_encode($response));
        }

        /** @var array<string, mixed> $result */
        $result = $response['result'];
        $payUrl = $result['bot_invoice_url'] ?? $result['pay_url'] ?? null;

        if (!is_string($payUrl) || !isset($result['invoice_id'])) {
            throw new PaymentException('CryptoBot response missing invoice_id or payment URL.');
        }

        return new PaymentResponse(
            transactionId: (string) $result['invoice_id'],
            paymentUrl: $payUrl,
            status: PaymentStatus::Pending,
            rawResponse: $response,
        );
    }

    public function handleWebhook(ServerRequestInterface $request): WebhookPayload
    {
        $rawBody = (string) $request->getBody();
        $signature = $request->getHeaderLine('Crypto-Pay-API-Signature');

        $secret = hash('sha256', $this->apiToken, true);
        $expectedSignature = hash_hmac('sha256', $rawBody, $secret);

        if ($signature === '' || !hash_equals($expectedSignature, $signature)) {
            throw new PaymentException('Invalid CryptoBot webhook signature.');
        }

        $data = $this->parseJsonBody($rawBody);

        if (($data['update_type'] ?? '') !== 'invoice_paid' || !is_array($data['payload'] ?? null)) {
            return new WebhookPayload(
                transactionId: '',
                orderId: '',
                status: PaymentStatus::Ignored,
                amount: 0,
                currency: '',
                rawPayload: $data,
            );
        }

        /** @var array<string, mixed> $invoice */
        $invoice = $data['payload'];

        $status = match ($invoice['status'] ?? '') {
            'paid' => PaymentStatus::Paid,
            'expired' => PaymentStatus::Canceled,
            default => PaymentStatus::Pending,
        };

        return new WebhookPayload(
            transactionId: (string) ($invoice['invoice_id'] ?? ''),
            orderId: (string) ($invoice['payload'] ?? ''),
            status: $status,
            amount: (float) ($invoice['amount'] ?? 0),
            currency: (string) ($invoice['asset'] ?? ''),
            rawPayload: $data,
        );
    }
}
