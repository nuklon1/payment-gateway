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

final readonly class CryptoBotDriver extends AbstractJsonDriver
{
    private const array FIAT_CURRENCIES = ['RUB', 'USD', 'EUR'];

    public function __construct(
        private string $apiToken,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        private string $baseUrl = 'https://pay.crypt.bot/api',
    ) {
        parent::__construct($httpClient, $requestFactory, $streamFactory);
    }

    public function create(CreatePaymentRequest $request): PaymentResponse
    {
        $currency = $request->money->currency;

        $payload = [
            'amount' => $request->money->amount,
            'description' => $request->description,
            'payload' => $request->orderId,
        ];

        // Поддержка как прямой оплаты в крипте (USDT/TON), так и фиатного счета (RUB -> крипта по курсу CryptoBot)
        if (in_array($currency, self::FIAT_CURRENCIES, true)) {
            $payload['currency_type'] = 'fiat';
            $payload['fiat'] = $currency;
        } else {
            $payload['currency_type'] = 'crypto';
            $payload['asset'] = $currency;
        }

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
                money: null,
                rawPayload: $data,
            );
        }

        /** @var array<string, mixed> $invoice */
        $invoice = $data['payload'];

        return $this->mapInvoiceToPayload($invoice);
    }

    public function checkStatus(string $transactionId): WebhookPayload
    {
        $response = $this->sendJson(
            method: 'POST',
            url: rtrim($this->baseUrl, '/') . '/getInvoices',
            payload: [
                'invoice_ids' => $transactionId,
            ],
            headers: ['Crypto-Pay-API-Token' => $this->apiToken],
        );

        if (($response['ok'] ?? false) !== true || !isset($response['result']['items']) || !is_array($response['result']['items'])) {
            throw new PaymentException('CryptoBot getInvoices error: ' . json_encode($response));
        }

        /** @var array<string, mixed>|null $invoice */
        $invoice = $response['result']['items'][0] ?? null;
        if ($invoice === null) {
            throw new PaymentException("CryptoBot invoice [{$transactionId}] not found.");
        }

        return $this->mapInvoiceToPayload($invoice, $transactionId);
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function mapInvoiceToPayload(array $invoice, string $fallbackTransactionId = ''): WebhookPayload
    {
        $status = match ($invoice['status'] ?? '') {
            'paid' => PaymentStatus::Paid,
            'expired' => PaymentStatus::Canceled,
            default => PaymentStatus::Pending,
        };

        $currency = ($invoice['currency_type'] ?? 'crypto') === 'fiat'
            ? (string) ($invoice['fiat'] ?? '')
            : (string) ($invoice['asset'] ?? '');

        try {
            $money = new Money(
                amount: (string) ($invoice['amount'] ?? '0'),
                currency: $currency,
            );
        } catch (InvalidArgumentException $e) {
            throw new PaymentException('Invalid CryptoBot invoice amount or currency: ' . $e->getMessage(), 0, $e);
        }

        return new WebhookPayload(
            transactionId: (string) ($invoice['invoice_id'] ?? $fallbackTransactionId),
            orderId: (string) ($invoice['payload'] ?? ''),
            status: $status,
            money: $money,
            rawPayload: $invoice,
        );
    }
}
