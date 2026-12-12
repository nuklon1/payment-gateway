<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests;

use Nuklon\PaymentGateway\Drivers\PlategaDriver;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\Tests\Support\MockHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlategaDriverTest extends TestCase
{
    private Psr17Factory $factory;
    private MockHttpClient $httpClient;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->httpClient = new MockHttpClient();
    }

    /**
     * Проверяет создание платежа без paymentMethod: идёт в /v2/transaction/process и передаёт заголовки/параметры
     *
     * @return void
     * @throws \JsonException
     */
    public function testCreateWithoutPaymentMethodUsesV2Endpoint(): void
    {
        $driver = new PlategaDriver(
            merchantId: 'merch_1',
            secretKey: 'sec_1',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
            baseUrl: 'https://payplatform.cc',
        );

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode([
                    'transactionId' => 'pl_tx_10',
                    'redirect' => 'https://payplatform.cc/pay/pl_tx_10',
                ]))
            )
        );

        $response = $driver->create(new CreatePaymentRequest(
            orderId: 'order-10',
            amount: 500,
            currency: 'rub',
            description: 'Order #10',
            returnUrl: 'https://example.com/ok',
            failUrl: 'https://example.com/fail',
            extra: ['metadata' => ['user_id' => 42]],
        ));

        self::assertSame('pl_tx_10', $response->transactionId);
        self::assertSame('https://payplatform.cc/pay/pl_tx_10', $response->paymentUrl);
        self::assertSame(PaymentStatus::Pending, $response->status);

        $sent = $this->httpClient->sentRequests[0];
        self::assertSame('/v2/transaction/process', $sent->getUri()->getPath());
        self::assertSame('merch_1', $sent->getHeaderLine('X-MerchantId'));
        self::assertSame('sec_1', $sent->getHeaderLine('X-Secret'));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $sent->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('paymentMethod', $body);
        self::assertSame('RUB', $body['paymentDetails']['currency']);
        self::assertSame('https://example.com/ok', $body['return']);
        self::assertSame('https://example.com/fail', $body['failedUrl']);
        self::assertSame(['user_id' => 42], $body['metadata']);
    }

    /**
     * Проверяет создание платежа с paymentMethod: идёт в /transaction/process и приводит paymentMethod к int
     *
     * @return void
     * @throws \JsonException
     */
    public function testCreateWithPaymentMethodUsesStandardEndpoint(): void
    {
        $driver = new PlategaDriver(
            merchantId: 'merch_1',
            secretKey: 'sec_1',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
        );

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode([
                    'transactionId' => 'pl_tx_11',
                    'url' => 'https://payplatform.cc/sbp/pl_tx_11',
                ]))
            )
        );

        $response = $driver->create(new CreatePaymentRequest(
            orderId: 'order-11',
            amount: 1200,
            currency: 'RUB',
            description: 'SBP order',
            extra: ['paymentMethod' => '2'],
        ));

        self::assertSame('pl_tx_11', $response->transactionId);
        self::assertSame('https://payplatform.cc/sbp/pl_tx_11', $response->paymentUrl);

        $sent = $this->httpClient->sentRequests[0];
        self::assertSame('/transaction/process', $sent->getUri()->getPath());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $sent->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $body['paymentMethod']);
    }

    /**
     * Проверяет маппинг статусов вебхука Platega в единый enum PaymentStatus
     *
     * @param string $gatewayStatus
     * @param PaymentStatus $expectedStatus
     * @return void
     * @throws \JsonException
     */
    #[DataProvider('webhookStatusProvider')]
    public function testWebhookStatuses(string $gatewayStatus, PaymentStatus $expectedStatus): void
    {
        $driver = new PlategaDriver(
            merchantId: 'merch_1',
            secretKey: 'sec_1',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
        );

        $payload = json_encode([
            'id' => 'pl_tx_99',
            'payload' => 'order-99',
            'status' => $gatewayStatus,
            'amount' => 250.5,
            'currency' => 'RUB',
        ], JSON_THROW_ON_ERROR);

        $request = $this->factory->createServerRequest('POST', '/webhook/platega')
            ->withHeader('X-MerchantId', 'merch_1')
            ->withHeader('X-Secret', 'sec_1')
            ->withBody($this->factory->createStream($payload));

        $webhook = $driver->handleWebhook($request);

        self::assertSame('pl_tx_99', $webhook->transactionId);
        self::assertSame('order-99', $webhook->orderId);
        self::assertSame($expectedStatus, $webhook->status);
        self::assertSame(250.5, $webhook->amount);
        self::assertSame('RUB', $webhook->currency);
    }

    /**
     * @return iterable<string, array{0: string, 1: PaymentStatus}>
     */
    public static function webhookStatusProvider(): iterable
    {
        yield 'confirmed -> paid' => ['CONFIRMED', PaymentStatus::Paid];
        yield 'canceled -> canceled' => ['CANCELED', PaymentStatus::Canceled];
        yield 'chargebacked -> refunded' => ['CHARGEBACKED', PaymentStatus::Refunded];
        yield 'partially_refunded -> refunded' => ['PARTIALLY_REFUNDED', PaymentStatus::Refunded];
        yield 'disputed -> failed' => ['DISPUTED', PaymentStatus::Failed];
        yield 'unknown -> pending' => ['NEW', PaymentStatus::Pending];
    }

    /**
     * Проверяет отказ при неверных заголовках авторизации вебхука Platega
     *
     * @return void
     */
    public function testWebhookRejectsInvalidCredentials(): void
    {
        $driver = new PlategaDriver(
            merchantId: 'merch_1',
            secretKey: 'sec_1',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
        );

        $request = $this->factory->createServerRequest('POST', '/webhook/platega')
            ->withHeader('X-MerchantId', 'merch_1')
            ->withHeader('X-Secret', 'wrong_secret')
            ->withBody($this->factory->createStream('{}'));

        $this->expectException(PaymentException::class);
        $driver->handleWebhook($request);
    }
}
