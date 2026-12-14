<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\ValueObjects;

use InvalidArgumentException;
use Stringable;

final readonly class Money implements Stringable
{
    public string $amount;
    public string $currency;

    /**
     * @param string|int $amount Сумма в основных единицах ('100.50', '0.0045', 50)
     * @param string $currency Код валюты/актива ('RUB', 'USDT', 'TON', 'XTR')
     */
    public function __construct(string|int $amount, string $currency)
    {
        $normalizedCurrency = strtoupper(trim($currency));
        if ($normalizedCurrency === '' || !preg_match('/^[A-Z0-9_-]{2,15}$/', $normalizedCurrency)) {
            throw new InvalidArgumentException("Invalid currency code: '{$currency}'.");
        }

        $normalizedAmount = self::normalizeAmount((string) $amount);

        // Проверяем, что сумма больше нуля (для платежей 0 или отрицательное значение недопустимы)
        if (bccomp($normalizedAmount, '0', 18) <= 0) {
            throw new InvalidArgumentException("Payment amount must be greater than zero, got: '{$amount}'.");
        }

        $this->amount = $normalizedAmount;
        $this->currency = $normalizedCurrency;
    }

    /**
     * Фабрика для создания из минимальных единиц (например, 10050 копеек -> '100.50' RUB).
     * Удобно использовать в драйверах Сбера/Т-Банка при разборе вебхука.
     */
    public static function fromMinorUnits(int|string $minorAmount, string $currency, int $decimals = 2): self
    {
        if ($decimals < 0 || $decimals > 18) {
            throw new InvalidArgumentException("Decimals must be between 0 and 18, got: {$decimals}.");
        }

        $raw = trim((string) $minorAmount);
        if (!preg_match('/^\d+$/', $raw)) {
            throw new InvalidArgumentException("Minor units must be a positive integer string, got: '{$minorAmount}'.");
        }

        if ($decimals === 0) {
            return new self($raw, $currency);
        }

        $divisor = bcpow('10', (string) $decimals, 0);
        $majorAmount = bcdiv($raw, $divisor, $decimals);

        return new self($majorAmount, $currency);
    }

    /**
     * Семантическая фабрика для Telegram Stars (XTR).
     */
    public static function ofStars(int $stars): self
    {
        return new self($stars, 'XTR');
    }

    /**
     * Перевод в минимальные единицы (копейки/центы) для банковских шлюзов (Sber, T-Bank).
     * Бросит исключение, если у суммы больше знаков после запятой, чем поддерживает валюта
     * (например, попытка передать '10.555' RUB в копейки).
     */
    public function toMinorUnits(int $decimals = 2): int
    {
        if ($this->getScale() > $decimals) {
            throw new InvalidArgumentException(
                "Amount '{$this->amount}' {$this->currency} exceeds allowed precision of {$decimals} decimal places."
            );
        }

        $multiplier = bcpow('10', (string) $decimals, 0);
        $minor = bcmul($this->amount, $multiplier, 0);

        return (int) $minor;
    }

    /**
     * Форматирование с фиксированным количеством знаков после запятой (например, '100' -> '100.00' для ЮKassa).
     */
    public function format(int $decimals = 2): string
    {
        if ($this->getScale() > $decimals) {
            throw new InvalidArgumentException(
                "Amount '{$this->amount}' {$this->currency} cannot be formatted to {$decimals} decimals without precision loss."
            );
        }

        return bcadd($this->amount, '0', $decimals);
    }

    /**
     * Возвращает целое число (для Telegram Stars и шлюзов без дробных частей).
     * Если есть дробная часть — выбросит исключение.
     */
    public function toInt(): int
    {
        if (!$this->isWhole()) {
            throw new InvalidArgumentException(
                "Amount '{$this->amount}' {$this->currency} has fractional part and cannot be converted to integer."
            );
        }

        return (int) $this->amount;
    }

    /**
     * Проверка, является ли сумма целым числом (без дробной части).
     */
    public function isWhole(): bool
    {
        return $this->getScale() === 0;
    }

    /**
     * Возвращает количество значащих знаков после запятой.
     */
    public function getScale(): int
    {
        $pos = strpos($this->amount, '.');
        return $pos === false ? 0 : strlen($this->amount) - $pos - 1;
    }

    /**
     * Безопасное сравнение двух денежных сумм (для проверки в вебхуках).
     */
    public function equals(self $other): bool
    {
        return $this->currency === $other->currency
            && bccomp($this->amount, $other->amount, 18) === 0;
    }

    public function __toString(): string
    {
        return "{$this->amount} {$this->currency}";
    }

    /**
     * Приводит строку к каноническому виду:
     * '00100.5000' -> '100.5'
     * '100.00'     -> '100'
     * '.5'         -> '0.5'
     */
    private static function normalizeAmount(string $raw): string
    {
        $value = str_replace(',', '.', trim($raw));

        // Разрешаем только цифры и одну точку (никаких E-5 или пробелов)
        if (!preg_match('/^\d*(\.\d+)?$/', $value) || $value === '' || $value === '.') {
            throw new InvalidArgumentException("Invalid numeric amount format: '{$raw}'.");
        }

        if (str_starts_with($value, '.')) {
            $value = '0' . $value;
        }

        if (str_contains($value, '.')) {
            [$intPart, $fracPart] = explode('.', $value, 2);
            $intPart = ltrim($intPart, '0') ?: '0';
            $fracPart = rtrim($fracPart, '0');

            return $fracPart === '' ? $intPart : "{$intPart}.{$fracPart}";
        }

        return ltrim($value, '0') ?: '0';
    }
}
