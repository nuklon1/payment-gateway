<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\DTO;

use Nuklon\PaymentGateway\Enums\PaymentStatus;

final readonly class PaymentResponse
{
    /**
     * @param string $transactionId ID транзакции на стороне платежного шлюза
     * @param string $paymentUrl Готовая ссылка на оплату (HTTPS или https://t.me...)
     * @param PaymentStatus $status Начальный статус
     * @param array<string, mixed> $rawResponse Сырой ответ шлюза на случай отладки
     */
    public function __construct(
        public string $transactionId,
        public string $paymentUrl,
        public PaymentStatus $status = PaymentStatus::Pending,
        public array $rawResponse = [],
    ) {}
}
