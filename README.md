# Payment Gateway for PHP

[![Tests](https://github.com)](https://github.com)
[![PHP Version](https://shields.io)](https://php.net)
[![License](https://shields.io)](LICENSE)

Framework-agnostic PHP 8.4+ library providing a unified interface for accepting payments across **fiat gateways (Platega)**, **cryptocurrency (CryptoBot)**, and **Telegram Stars (`XTR`)**.

Built on PSR-7, PSR-17, and PSR-18 standards with zero framework dependencies and safe arbitrary-precision money handling (`ext-bcmath`).

---

## Features

- **Unified Driver Contract:** Create payments, handle incoming webhooks, and poll transaction statuses (`checkStatus`) through a single `PaymentDriverInterface`.
- **Precision-Safe `Money` Value Object:** Built-in normalization, protection against floating-point precision loss, and helpers for minor units (`toMinorUnits`), fixed decimals (`format`), and whole stars (`toInt`).
- **Built-in Drivers:**
  - **CryptoBot (`CryptoBotDriver`):** Supports both direct crypto assets (`USDT`, `TON`, `BTC`, etc.) and fiat invoices (`RUB`, `USD`, `EUR`) with automatic HMAC-SHA256 webhook signature verification.
  - **Telegram Stars (`TelegramStarsDriver`):** Creates `XTR` invoice links via `createInvoiceLink`, automatically confirms `pre_checkout_query`, and parses `successful_payment` updates.
  - **Platega (`PlategaDriver`):** Supports `/v2/transaction/process` and direct payment methods (`/transaction/process`), merchant header verification, and status polling.

---

## Requirements

- PHP `^8.4`
- `ext-json`
- `ext-bcmath`
- Any PSR-18 HTTP Client (`guzzlehttp/guzzle`, `symfony/http-client`, etc.) and PSR-17 HTTP Factories (`nyholm/psr7`, `guzzlehttp/psr7`, etc.)

---

## Installation

```bash
composer require nuklon/payment-gateway
```

If your project does not already include PSR-18 and PSR-17 implementations, install them alongside:

```bash
composer require guzzlehttp/guzzle nyholm/psr7
```

---

## Quick Start

### 1. Register Drivers in `PaymentManager`

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nuklon\PaymentGateway\Drivers\CryptoBotDriver;
use Nuklon\PaymentGateway\Drivers\PlategaDriver;
use Nuklon\PaymentGateway\Drivers\TelegramStarsDriver;
use Nuklon\PaymentGateway\PaymentManager;

$httpClient = new Client(['timeout' => 10]);
$psr17 = new Psr17Factory();

$manager = (new PaymentManager())
    ->register('cryptobot', new CryptoBotDriver(
        apiToken: 'YOUR_CRYPTO_PAY_TOKEN',
        httpClient: $httpClient,
        requestFactory: $psr17,
        streamFactory: $psr17,
        // baseUrl: 'https://crypt.bot', // Optional: for @CryptoTestnetBot
    ))
    ->register('stars', new TelegramStarsDriver(
        botToken: 'YOUR_TELEGRAM_BOT_TOKEN',
        httpClient: $httpClient,
        requestFactory: $psr17,
        streamFactory: $psr17,
        webhookSecretToken: 'YOUR_WEBHOOK_SECRET', // Optional: X-Telegram-Bot-Api-Secret-Token
    ))
    ->register('platega', new PlategaDriver(
        merchantId: 'YOUR_MERCHANT_ID',
        secretKey: 'YOUR_SECRET_KEY',
        httpClient: $httpClient,
        requestFactory: $psr17,
        streamFactory: $psr17,
    ));
```

---

### 2. Working with `Money`

Never pass raw floats for financial calculations. Use the immutable `Money` Value Object:

```php
use Nuklon\PaymentGateway\ValueObjects\Money;

// From major units (string or int)
$usdt = new Money('15.50', 'USDT');

// From minor units (e.g. 19900 kopeks -> '199' RUB)
$rub = Money::fromMinorUnits(19900, 'RUB', decimals: 2);

// Semantic helper for Telegram Stars (XTR)
$stars = Money::ofStars(150);

// Formatting & Conversions
$rub->format(2);        // '199.00'
$rub->toMinorUnits(2);  // 19900\)stars->toInt();        // 150

// Safe mathematical comparison (ignores trailing zeros and case)
$a = new Money('100.50', 'USDT');
$b = new Money('100.5', 'usdt');
$a->equals($b); // true
```

---

### 3. Creating a Payment

```php
use Nuklon\PaymentGateway\DTO\CreatePaymentRequest;
use Nuklon\PaymentGateway\ValueObjects\Money;

// 1. CryptoBot (fiat invoice in RUB or direct asset in USDT)
$cryptoPayment = $manager->driver('cryptobot')->create(new CreatePaymentRequest(
    orderId: 'order-1001',
    money: new Money(399, 'RUB'),
    description: 'VPN Subscription (1 Month)',
    returnUrl: 'https://example.com',
));

// 2. Telegram Stars
$starsPayment = $manager->driver('stars')->create(new CreatePaymentRequest(
    orderId: 'order-1002',
    money: Money::ofStars(200),
    description: 'VPN Subscription (1 Month)',
    extra: ['title' => 'Pro Plan'],
));

// 3. Platega (with optional specific paymentMethod, e.g. 2 = SBP)
$plategaPayment = $manager->driver('platega')->create(new CreatePaymentRequest(
    orderId: 'order-1003',
    money: Money::fromMinorUnits(29900, 'RUB'),
    description: 'VPN Subscription (1 Month)',
    returnUrl: 'https://example.com',
    failUrl: 'https://example.com',
    extra: ['paymentMethod' => 2],
));

// Redirect user or send button with URL:
$paymentUrl = $cryptoPayment->paymentUrl;
$gatewayTransactionId = $cryptoPayment->transactionId;
```

---

### 4. Handling Webhooks

Pass any PSR-7 `ServerRequestInterface` to `handleWebhook()`. Signature and secret token verification happen automatically:

```php
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Psr\Http\Message\ServerRequestInterface;

try {
    $payload = $manager->driver(driverName)->handleWebhook(serverRequest);

    // Service updates (e.g. Telegram pre_checkout_query) return Ignored status
    if ($payload->status === PaymentStatus::Ignored) {
        // Return HTTP 200 OK
        return;
    }

    if ($payload->status === PaymentStatus::Paid) {
        // Verify paid amount against your database order
        if ($payload->money !== null && $payload->money->equals($expectedOrderMoney)) {
            // Activate service for $payload->orderId
        }
    }
} catch (PaymentException $e) {
    // Invalid signature, malformed JSON, or gateway error -> return HTTP 400
}
```

---

### 5. Checking Payment Status (Reconciliation)

For background cron jobs checking pending payments when a webhook might have been missed:

```php
use Nuklon\PaymentGateway\Enums\PaymentStatus;
use Nuklon\PaymentGateway\Exceptions\UnsupportedOperationException;

try {
    $result = $manager->driver('cryptobot')->checkStatus($transactionId);

    if ($result->status === PaymentStatus::Paid) {
        // Fulfill order $result->orderId
    }
} catch (UnsupportedOperationException $e) {
    // Driver does not support status polling (e.g. Telegram Stars)
}
```

---

## License

This library is open-sourced software licensed under the [MIT license](LICENSE).
