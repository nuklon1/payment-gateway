<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\DTO;

use Nuklon\PaymentGateway\ValueObjects\Money;

final readonly class CreatePaymentRequest
{
    /**
     * @param string $orderId Внутренний ID заказа в вашей системе
     * @param Money $money
     * @param string $description Назначение платежа
     * @param string|null $returnUrl URL возврата после успешной оплаты
     * @param string|null $failUrl URL возврата при ошибке
     * @param array<string, mixed> $extra Дополнительные параметры для конкретного шлюза (например, paymentMethod для Platega)
     */
    public function __construct(
        public string $orderId,
        public Money $money,
        public string $description = '',
        public ?string $returnUrl = null,
        public ?string $failUrl = null,
        public array $extra = [],
    ) {}
}
