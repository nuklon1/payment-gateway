<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\DTO;

use Nuklon\PaymentGateway\Enums\PaymentStatus;

final readonly class WebhookPayload
{
    /**
     * @param string $transactionId ID транзакции в шлюзе
     * @param string $orderId Ваш внутренний ID заказа (из payload)
     * @param PaymentStatus $status Стандартизированный статус
     * @param int|float $amount Оплаченная сумма
     * @param string $currency Валюта
     * @param array<string, mixed> $rawPayload Исходные данные вебхука
     */
    public function __construct(
        public string $transactionId,
        public string $orderId,
        public PaymentStatus $status,
        public int|float $amount,
        public string $currency,
        public array $rawPayload = [],
    ) {}
}
