<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests\Drivers;

use Nuklon\PaymentGateway\Drivers\TelegramStarsDriver;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\Exceptions\UnsupportedOperationException;
use Nuklon\PaymentGateway\Tests\General\MockHttpClient;
use Nuklon\PaymentGateway\ValueObjects\Money;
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
     * Проверяет создание ссылки на оплату звездами и отклонение неподдерживаемой валюты
     */
    public function testCreateInvoiceLinkAndRejectNonXtrCurrency(): void
    {
        $driver = new TelegramStarsDriver(
            botToken: '123:ABC',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
        );

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode([
                    'ok' => true,
                    'result' => 'https://t.me',
                ]))
            )
        );

        $response = $driver->create(new CreatePaymentRequest(
            orderId: 'order-200',
            money: Money::ofStars(50),
            description: '50 Stars Pack',
        ));

        self::assertSame('order-200', $response->transactionId);
        self::assertSame('https://t.me', $response->paymentUrl);
        self::assertSame(PaymentStatus::Pending, $response->status);

        $sentBody = json_decode((string) $this->httpClient->sentRequests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('XTR', $sentBody['currency']);
        self::assertSame(50, $sentBody['prices'][0]['amount']);

        $this->expectException(PaymentException::class);
        $driver->create(new CreatePaymentRequest('order-201', new Money(100, 'RUB')));
    }

    /**
     * Проверяет подтверждение pre_checkout_query (с вызовом answerPreCheckoutQuery) и разбор successful_payment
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
        self::assertNull($preCheckoutRes->money);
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
        self::assertNotNull($paidRes->money);
        self::assertSame('50', $paidRes->money->amount);
        self::assertSame('XTR', $paidRes->money->currency);
        self::assertSame(50, $paidRes->money->toInt());
    }

    public function testCheckStatusThrowsUnsupportedOperationException(): void
    {
        $driver = new TelegramStarsDriver('123:ABC', $this->httpClient, $this->factory, $this->factory);

        $this->expectException(UnsupportedOperationException::class);
        $driver->checkStatus('order-200');
    }
}
