<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway;

use Nuklon\PaymentGateway\Contracts\PaymentDriverInterface;
use Nuklon\PaymentGateway\Exceptions\PaymentException;

final class PaymentManager
{
    /** @var array<string, PaymentDriverInterface> */
    private array $drivers = [];

    public function register(string $name, PaymentDriverInterface $driver): self
    {
        $this->drivers[$name] = $driver;
        return $this;
    }

    public function driver(string $name): PaymentDriverInterface
    {
        return $this->drivers[$name]
            ?? throw new PaymentException("Payment driver [{$name}] is not registered.");
    }
}
