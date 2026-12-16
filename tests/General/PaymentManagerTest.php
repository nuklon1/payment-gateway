<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests\General;

use LogicException;
use Nuklon\PaymentGateway\Contracts\PaymentDriverInterface;
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\DTO\PaymentResponse;
use Nuklon\PaymentGateway\DTO\WebhookPayload;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Nuklon\PaymentGateway\PaymentManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class PaymentManagerTest extends TestCase
{
    /**
     * Проверяет регистрацию драйвера, fluent-возврат $this и получение драйвера по имени
     *
     * @return void
     */
    public function testRegisterAndResolveDriver(): void
    {
        $driver = new class implements PaymentDriverInterface {
            public function create(CreatePaymentRequest $request): PaymentResponse
            {
                return new PaymentResponse('tx-1', 'https://example.test/pay');
            }

            public function handleWebhook(ServerRequestInterface $request): WebhookPayload
            {
                throw new LogicException('Not used');
            }

            public function checkStatus(string $transactionId): WebhookPayload
            {
                throw new LogicException('Not used');
            }
        };

        $manager = new PaymentManager();
        $returned = $manager->register('stub', $driver);

        self::assertSame($manager, $returned);
        self::assertSame($driver, $manager->driver('stub'));
    }

    /**
     * Проверяет, что запрос незарегистрированного драйвера выбрасывает PaymentException
     *
     * @return void
     */
    public function testThrowsOnUnregisteredDriver(): void
    {
        $manager = new PaymentManager();

        try {
            $manager->driver('missing');
            self::fail('Expected PaymentException for unregistered driver.');
        } catch (PaymentException $e) {
            self::assertSame('Payment driver [missing] is not registered.', $e->getMessage());
        }
    }
}
