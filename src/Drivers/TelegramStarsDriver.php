<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Drivers;

use InvalidArgumentException;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\DTO\PaymentResponse;
use Nuklon\PaymentGateway\DTO\WebhookPayload;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\Exceptions\UnsupportedOperationException;
use Nuklon\PaymentGateway\ValueObjects\Money;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class TelegramStarsDriver extends AbstractJsonDriver
{
    public function __construct(
        private string $botToken,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        private ?string $webhookSecretToken = null, // Задается в setWebhook(secret_token: ...)
        private string $baseUrl = 'https://api.telegram.org',
    ) {
        parent::__construct($httpClient, $requestFactory, $streamFactory);
    }

    public function create(CreatePaymentRequest $request): PaymentResponse
    {
        if ($request->money->currency !== 'XTR') {
            throw new PaymentException(
                "TelegramStarsDriver supports only XTR currency, got '{$request->money->currency}'."
            );
        }

        try {
            $starsAmount = $request->money->toInt();
        } catch (InvalidArgumentException $e) {
            throw new PaymentException('Telegram Stars amount must be a whole integer: ' . $e->getMessage(), 0, $e);
        }

        $title = (string) ($request->extra['title'] ?? 'Оплата заказа #' . $request->orderId);
        $description = $request->description !== '' ? $request->description : $title;

        $response = $this->sendJson(
            method: 'POST',
            url: $this->botMethodUrl('createInvoiceLink'),
            payload: [
                'title' => $title,
                'description' => $description,
                'payload' => $request->orderId,
                'provider_token' => '', // Для Telegram Stars всегда пустая строка
                'currency' => 'XTR',
                'prices' => [
                    [
                        'label' => $title,
                        'amount' => $starsAmount,
                    ],
                ],
            ],
        );

        if (($response['ok'] ?? false) !== true || !is_string($response['result'] ?? null)) {
            throw new PaymentException('Telegram createInvoiceLink failed: ' . json_encode($response));
        }

        // createInvoiceLink не возвращает ID инвойса до момента оплаты, поэтому используем orderId
        return new PaymentResponse(
            transactionId: $request->orderId,
            paymentUrl: $response['result'],
            status: PaymentStatus::Pending,
            rawResponse: $response,
        );
    }

    public function handleWebhook(ServerRequestInterface $request): WebhookPayload
    {
        if ($this->webhookSecretToken !== null) {
            $headerToken = $request->getHeaderLine('X-Telegram-Bot-Api-Secret-Token');
            if (!hash_equals($this->webhookSecretToken, $headerToken)) {
                throw new PaymentException('Invalid Telegram webhook secret token.');
            }
        }

        $update = $this->parseJsonBody((string) $request->getBody());

        // Шаг 1: Telegram спрашивает подтверждение перед списанием звезд
        if (isset($update['pre_checkout_query']) && is_array($update['pre_checkout_query'])) {
            $queryId = (string) ($update['pre_checkout_query']['id'] ?? '');
            $orderId = (string) ($update['pre_checkout_query']['invoice_payload'] ?? '');

            if ($queryId !== '') {
                $this->sendJson(
                    method: 'POST',
                    url: $this->botMethodUrl('answerPreCheckoutQuery'),
                    payload: [
                        'pre_checkout_query_id' => $queryId,
                        'ok' => true,
                    ],
                );
            }

            return new WebhookPayload(
                transactionId: $queryId,
                orderId: $orderId,
                status: PaymentStatus::Ignored,
                money: null,
                rawPayload: $update,
            );
        }

        // Шаг 2: Успешная оплата
        if (isset($update['message']['successful_payment']) && is_array($update['message']['successful_payment'])) {
            /** @var array<string, mixed> $payment */
            $payment = $update['message']['successful_payment'];
            $totalAmount = (int) ($payment['total_amount'] ?? 0);

            try {
                $money = Money::ofStars($totalAmount);
            } catch (InvalidArgumentException $e) {
                throw new PaymentException('Invalid Telegram Stars amount in webhook: ' . $e->getMessage(), 0, $e);
            }

            return new WebhookPayload(
                transactionId: (string) ($payment['telegram_payment_charge_id'] ?? ''),
                orderId: (string) ($payment['invoice_payload'] ?? ''),
                status: PaymentStatus::Paid,
                money: $money,
                rawPayload: $update,
            );
        }

        // Остальные апдейты бота (обычные сообщения и т.д.)
        return new WebhookPayload(
            transactionId: '',
            orderId: '',
            status: PaymentStatus::Ignored,
            money: null,
            rawPayload: $update,
        );
    }

    private function botMethodUrl(string $method): string
    {
        return rtrim($this->baseUrl, '/') . '/bot' . $this->botToken . '/' . $method;
    }

    public function checkStatus(string $transactionId): WebhookPayload
    {
        throw new UnsupportedOperationException('TelegramStarsDriver does not support checking payment status via API.');
    }
}
