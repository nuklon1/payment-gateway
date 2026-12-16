<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Drivers;

use InvalidArgumentException;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\DTO\PaymentResponse;
use Nuklon\PaymentGateway\DTO\WebhookPayload;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\ValueObjects\Money;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class PlategaDriver extends AbstractJsonDriver
{
    public function __construct(
        private string $merchantId,
        private string $secretKey,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        private string $baseUrl = 'https://platega.io',
    ) {
        parent::__construct($httpClient, $requestFactory, $streamFactory);
    }

    public function create(CreatePaymentRequest $request): PaymentResponse
    {
        try {
            $formattedAmount = $request->money->format(2);
        } catch (InvalidArgumentException $e) {
            throw new PaymentException('Invalid amount precision for Platega: ' . $e->getMessage(), 0, $e);
        }

        $payload = [
            'paymentDetails' => [
                'amount' => $formattedAmount,
                'currency' => $request->money->currency,
            ],
            'description' => $request->description,
            'payload' => $request->orderId,
        ];

        // Если передан конкретный метод (например, 2 = СБП, 11 = карта), используем /transaction/process
        // Если не передан — /v2/transaction/process (выбор метода на стороне формы)
        if (isset($request->extra['paymentMethod'])) {
            $payload['paymentMethod'] = (int) $request->extra['paymentMethod'];
            $endpoint = '/transaction/process';
        } else {
            $endpoint = '/v2/transaction/process';
        }

        if ($request->returnUrl !== null) {
            $payload['return'] = $request->returnUrl;
        }
        if ($request->failUrl !== null) {
            $payload['failedUrl'] = $request->failUrl;
        }
        if (isset($request->extra['metadata']) && is_array($request->extra['metadata'])) {
            $payload['metadata'] = $request->extra['metadata'];
        }

        $data = $this->sendJson(
            method: 'POST',
            url: rtrim($this->baseUrl, '/') . $endpoint,
            payload: $payload,
            headers: [
                'X-MerchantId' => $this->merchantId,
                'X-Secret' => $this->secretKey,
            ],
        );

        $paymentUrl = $data['redirect'] ?? $data['url'] ?? null;
        $transactionId = $data['transactionId'] ?? null;

        if (!is_string($paymentUrl) || !is_string($transactionId)) {
            throw new PaymentException('Platega response missing transactionId or redirect/url.');
        }

        return new PaymentResponse(
            transactionId: $transactionId,
            paymentUrl: $paymentUrl,
            status: PaymentStatus::Pending,
            rawResponse: $data,
        );
    }

    public function handleWebhook(ServerRequestInterface $request): WebhookPayload
    {
        $incomingMerchant = $request->getHeaderLine('X-MerchantId');
        $incomingSecret = $request->getHeaderLine('X-Secret');

        if (
            !hash_equals($this->merchantId, $incomingMerchant)
            || !hash_equals($this->secretKey, $incomingSecret)
        ) {
            throw new PaymentException('Invalid Platega webhook credentials.');
        }

        $data = $this->parseJsonBody((string) $request->getBody());

        return $this->mapTransactionToPayload($data);
    }

    public function checkStatus(string $transactionId): WebhookPayload
    {
        $data = $this->sendJson(
            method: 'GET',
            url: rtrim($this->baseUrl, '/') . '/transaction/' . urlencode($transactionId),
            headers: [
                'X-MerchantId' => $this->merchantId,
                'X-Secret' => $this->secretKey,
            ],
        );

        return $this->mapTransactionToPayload($data, $transactionId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function mapTransactionToPayload(array $data, string $fallbackTransactionId = ''): WebhookPayload
    {
        $status = match ($data['status'] ?? '') {
            'CONFIRMED' => PaymentStatus::Paid,
            'CANCELED' => PaymentStatus::Canceled,
            'CHARGEBACKED', 'PARTIALLY_REFUNDED' => PaymentStatus::Refunded,
            'DISPUTED' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };

        try {
            $money = new Money(
                amount: (string) ($data['paymentDetails']['amount'] ?? $data['amount'] ?? '0'),
                currency: (string) ($data['paymentDetails']['currency'] ?? $data['currency'] ?? 'RUB'),
            );
        } catch (InvalidArgumentException $e) {
            throw new PaymentException('Invalid Platega transaction amount or currency: ' . $e->getMessage(), 0, $e);
        }

        return new WebhookPayload(
            transactionId: (string) ($data['id'] ?? $data['transactionId'] ?? $fallbackTransactionId),
            orderId: (string) ($data['payload'] ?? ''),
            status: $status,
            money: $money,
            rawPayload: $data,
        );
    }
}
