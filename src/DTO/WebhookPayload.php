<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\DTO;

use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\ValueObjects\Money;

final readonly class WebhookPayload
{
    /**
     * @param string $transactionId ID транзакции в шлюзе
     * @param string $orderId Ваш внутренний ID заказа (из payload)
     * @param PaymentStatus $status Стандартизированный статус
     * @param Money|null $money Оплаченная сумма, если хук с реальным платежом, а не с служебным апдейтом
     * @param array<string, mixed> $rawPayload Исходные данные вебхука
     */
    public function __construct(
        public string $transactionId,
        public string $orderId,
        public PaymentStatus $status,
        public ?Money $money = null,
        public array $rawPayload = [],
    ) {}
}
