<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Contracts;

use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\DTO\PaymentResponse;
use Nuklon\PaymentGateway\DTO\WebhookPayload;
use Psr\Http\Message\ServerRequestInterface;

interface PaymentDriverInterface
{
    public function create(CreatePaymentRequest $request): PaymentResponse;

    public function handleWebhook(ServerRequestInterface $request): WebhookPayload;

    public function checkStatus(string $transactionId): WebhookPayload;
}
