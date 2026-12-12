<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests;

use Nuklon\PaymentGateway\Drivers\CryptoBotDriver;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\Tests\Support\MockHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JsonTransportErrorsTest extends TestCase
{
    private Psr17Factory $factory;
    private MockHttpClient $httpClient;
    private CryptoBotDriver $driver;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->httpClient = new MockHttpClient();
        $this->driver = new CryptoBotDriver(
            apiToken: 'test_token',
            httpClient: $this->httpClient,
            requestFactory: $this->factory,
            streamFactory: $this->factory,
            baseUrl: 'https://cryptobot.test',
        );
    }

    /**
     * Проверяет оборачивание ошибки HTTP-транспорта в PaymentException с сохранением исходного исключения
     *
     * @return void
     */
    public function testHttpTransportExceptionWrapsIntoPaymentException(): void
    {
        $this->httpClient->enqueueException(new RuntimeException('Network timeout'));

        try {
            $this->driver->create(new CreatePaymentRequest('ord-1', 10, 'USDT'));
            self::fail('Expected PaymentException on transport error.');
        } catch (PaymentException $e) {
            self::assertSame('HTTP transport error: Network timeout', $e->getMessage());
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
        }
    }

    /**
     * Проверяет выброс PaymentException, если шлюз вернул невалидный JSON (например, HTML-страницу ошибки)
     *
     * @return void
     */
    public function testInvalidJsonResponseThrowsPaymentException(): void
    {
        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(200)->withBody(
                $this->factory->createStream('<html>502 Bad Gateway</html>')
            )
        );

        try {
            $this->driver->create(new CreatePaymentRequest('ord-1', 10, 'USDT'));
            self::fail('Expected PaymentException on invalid JSON response.');
        } catch (PaymentException $e) {
            self::assertStringContainsString('Invalid JSON response (HTTP 200):', $e->getMessage());
        }
    }

    /**
     * Проверяет выброс PaymentException при HTTP >= 400 и извлечение текста ошибки из ответа шлюза
     *
     * @return void
     */
    public function testHttpErrorStatusThrowsPaymentExceptionWithMessage(): void
    {
        $this->httpClient->enqueueResponse(
            $this->factory->createResponse(400)->withBody(
                $this->factory->createStream((string) json_encode([
                    'message' => 'Amount is too small',
                ]))
            )
        );

        try {
            $this->driver->create(new CreatePaymentRequest('ord-1', 0.001, 'USDT'));
            self::fail('Expected PaymentException on HTTP 400 error.');
        } catch (PaymentException $e) {
            self::assertSame('Gateway error (HTTP 400): Amount is too small', $e->getMessage());
        }
    }

    /**
     * Проверяет выброс PaymentException при битом JSON в теле входящего вебхука
     *
     * @return void
     */
    public function testInvalidWebhookJsonThrowsPaymentException(): void
    {
        $rawBody = '{broken_json';
        $signature = hash_hmac('sha256', $rawBody, hash('sha256', 'test_token', true));

        $request = $this->factory->createServerRequest('POST', '/webhook/cryptobot')
            ->withHeader('Crypto-Pay-API-Signature', $signature)
            ->withBody($this->factory->createStream($rawBody));

        try {
            $this->driver->handleWebhook($request);
            self::fail('Expected PaymentException on invalid webhook JSON.');
        } catch (PaymentException $e) {
            self::assertStringContainsString('Invalid webhook JSON payload:', $e->getMessage());
        }
    }
}
