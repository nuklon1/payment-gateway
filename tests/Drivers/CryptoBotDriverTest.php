<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests\Drivers;

use Nuklon\PaymentGateway\Drivers\CryptoBotDriver;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\Tests\General\MockHttpClient;
use Nuklon\PaymentGateway\ValueObjects\Money;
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
            money: new Money('15.5', 'usdt'),
            description: 'Test order',
            returnUrl: 'https://example.com/done',
        ));

        self::assertSame('98765', $created->transactionId);
        self::assertSame('https://t.me/CryptoBot?start=IV98765', $created->paymentUrl);
        self::assertSame(PaymentStatus::Pending, $created->status);

        // Проверяем, что в API ушли корректные поля для крипты
        $sentPayload = json_decode((string) $this->httpClient->sentRequests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('crypto', $sentPayload['currency_type']);
        self::assertSame('USDT', $sentPayload['asset']);
        self::assertSame('15.5', $sentPayload['amount']);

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
        self::assertNotNull($webhook->money);
        self::assertSame('15.5', $webhook->money->amount);
        self::assertSame('USDT', $webhook->money->currency);
    }

    /**
     * Проверяет создание фиатного инвойса (RUB) и разбор фиатного вебхука
     */
    public function testCreateAndWebhookFiatInvoice(): void
    {
        $token = 'test_crypto_token';
        $driver = new CryptoBotDriver($token, $this->httpClient, $this->factory, $this->factory);

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode([
                    'ok' => true,
                    'result' => [
                        'invoice_id' => 555,
                        'bot_invoice_url' => 'https://t.me',
                    ],
                ]))
            )
        );

        $driver->create(new CreatePaymentRequest(
            orderId: 'order-fiat',
            money: new Money(399, 'RUB'),
        ));

        $sentPayload = json_decode((string) $this->httpClient->sentRequests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('fiat', $sentPayload['currency_type']);
        self::assertSame('RUB', $sentPayload['fiat']);
        self::assertSame('399', $sentPayload['amount']);

        $rawBody = (string) json_encode([
            'update_type' => 'invoice_paid',
            'payload' => [
                'invoice_id' => 555,
                'payload' => 'order-fiat',
                'status' => 'paid',
                'currency_type' => 'fiat',
                'fiat' => 'RUB',
                'amount' => '399.00',
            ],
        ]);
        $signature = hash_hmac('sha256', $rawBody, hash('sha256', $token, true));

        $webhookRequest = $this->factory->createServerRequest('POST', '/webhook/cryptobot')
            ->withHeader('Crypto-Pay-API-Signature', $signature)
            ->withBody($this->factory->createStream($rawBody));

        $webhook = $driver->handleWebhook($webhookRequest);

        self::assertNotNull($webhook->money);
        self::assertTrue($webhook->money->equals(new Money(399, 'RUB')));
    }

    /**
     * Проверяет, что вебхук с некорректной подписью Crypto-Pay-API-Signature отклоняется с PaymentException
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

    public function testCheckStatusReturnsPaidPayload(): void
    {
        $driver = new CryptoBotDriver('test_crypto_token', $this->httpClient, $this->factory, $this->factory);

        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream((string) json_encode([
                    'ok' => true,
                    'result' => [
                        'items' => [
                            [
                                'invoice_id' => 98765,
                                'payload' => 'order-100',
                                'status' => 'paid',
                                'currency_type' => 'fiat',
                                'fiat' => 'RUB',
                                'amount' => '199.00',
                            ],
                        ],
                    ],
                ]))
            )
        );

        $result = $driver->checkStatus('98765');

        self::assertSame(PaymentStatus::Paid, $result->status);
        self::assertSame('98765', $result->transactionId);
        self::assertSame('order-100', $result->orderId);
        self::assertNotNull($result->money);
        self::assertTrue($result->money->equals(new Money(199, 'RUB')));

        $sentBody = json_decode((string) $this->httpClient->sentRequests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('98765', $sentBody['invoice_ids']);
    }
}
