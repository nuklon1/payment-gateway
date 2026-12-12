<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests;

use Nuklon\PaymentGateway\Drivers\CryptoBotDriver;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\Tests\Support\MockHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

final class CryptoBotDriverTest extends TestCase
{
    private Psr17Factory $factory;
    private MockHttpClient $httpClient;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->httpClient = new MockHttpClient();
    }

    /**
     * Проверяет создание инвойса в CryptoBot и разбор валидного вебхука об оплате (invoice_paid -> Paid)
     *
     * @return void
     */
    public function testCreateAndWebhookPaid(): void
    {
        $token = 'test_crypto_token';
        $driver = new CryptoBotDriver($token, $this->httpClient, $this->factory, $this->factory);

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode([
                    'ok' => true,
                    'result' => [
                        'invoice_id' => 98765,
                        'bot_invoice_url' => 'https://t.me/CryptoBot?start=IV98765',
                    ],
                ]))
            )
        );

        $created = $driver->create(new CreatePaymentRequest(
            orderId: 'order-100',
            amount: 15.5,
            currency: 'usdt',
            description: 'Test order',
            returnUrl: 'https://example.com/done',
        ));

        self::assertSame('98765', $created->transactionId);
        self::assertSame('https://t.me/CryptoBot?start=IV98765', $created->paymentUrl);
        self::assertSame(PaymentStatus::Pending, $created->status);

        $rawBody = (string) json_encode([
            'update_type' => 'invoice_paid',
            'payload' => [
                'invoice_id' => 98765,
                'payload' => 'order-100',
                'status' => 'paid',
                'amount' => '15.5',
                'asset' => 'USDT',
            ],
        ]);
        $signature = hash_hmac('sha256', $rawBody, hash('sha256', $token, true));

        $webhookRequest = $this->factory->createServerRequest('POST', '/webhook/cryptobot')
            ->withHeader('Crypto-Pay-API-Signature', $signature)
            ->withBody($this->factory->createStream($rawBody));

        $webhook = $driver->handleWebhook($webhookRequest);

        self::assertSame(PaymentStatus::Paid, $webhook->status);
        self::assertSame('98765', $webhook->transactionId);
        self::assertSame('order-100', $webhook->orderId);
        self::assertSame(15.5, $webhook->amount);
        self::assertSame('USDT', $webhook->currency);
    }

    /**
     * Проверяет, что вебхук с некорректной подписью Crypto-Pay-API-Signature отклоняется с PaymentException
     *
     * @return void
     */
    public function testRejectsInvalidSignature(): void
    {
        $driver = new CryptoBotDriver('secret', $this->httpClient, $this->factory, $this->factory);

        $request = $this->factory->createServerRequest('POST', '/webhook/cryptobot')
            ->withHeader('Crypto-Pay-API-Signature', 'bad_sig')
            ->withBody($this->factory->createStream('{}'));

        $this->expectException(PaymentException::class);
        $driver->handleWebhook($request);
    }
}
