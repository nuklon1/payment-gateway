<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests;

use Nuklon\PaymentGateway\Drivers\TelegramStarsDriver;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Tests\Support\MockHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

final class TelegramStarsDriverTest extends TestCase
{
    private Psr17Factory $factory;
    private MockHttpClient $httpClient;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->httpClient = new MockHttpClient();
    }

    /**
     * Проверяет подтверждение pre_checkout_query (с вызовом answerPreCheckoutQuery) и разбор successful_payment
     *
     * @return void
     */
    public function testPreCheckoutAndSuccessfulPayment(): void
    {
        $driver = new TelegramStarsDriver(
            botToken: '123:ABC',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
            webhookSecretToken: 'tg_secret',
        );

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode(['ok' => true, 'result' => true]))
            )
        );

        $preCheckoutBody = (string) json_encode([
            'update_id' => 1,
            'pre_checkout_query' => [
                'id' => 'pcq_1',
                'invoice_payload' => 'order-200',
                'total_amount' => 50,
                'currency' => 'XTR',
            ],
        ]);

        $preCheckoutReq = $this->factory->createServerRequest('POST', '/webhook/tg')
            ->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg_secret')
            ->withBody($this->factory->createStream($preCheckoutBody));

        $preCheckoutRes = $driver->handleWebhook($preCheckoutReq);
        self::assertSame(PaymentStatus::Ignored, $preCheckoutRes->status);
        self::assertCount(1, $this->httpClient->sentRequests);
        self::assertStringContainsString('/answerPreCheckoutQuery', (string) $this->httpClient->sentRequests[0]->getUri());

        $paidBody = (string) json_encode([
            'update_id' => 2,
            'message' => [
                'successful_payment' => [
                    'telegram_payment_charge_id' => 'tg_charge_777',
                    'invoice_payload' => 'order-200',
                    'total_amount' => 50,
                    'currency' => 'XTR',
                ],
            ],
        ]);

        $paidReq = $this->factory->createServerRequest('POST', '/webhook/tg')
            ->withHeader('X-Telegram-Bot-Api-Secret-Token', 'tg_secret')
            ->withBody($this->factory->createStream($paidBody));

        $paidRes = $driver->handleWebhook($paidReq);
        self::assertSame(PaymentStatus::Paid, $paidRes->status);
        self::assertSame('tg_charge_777', $paidRes->transactionId);
        self::assertSame('order-200', $paidRes->orderId);
        self::assertSame(50, $paidRes->amount);
    }
}
