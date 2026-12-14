<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests\General;

use InvalidArgumentException;
use Nuklon\PaymentGateway\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function testNormalizesAmountAndCurrency(): void
    {
        $money = new Money(' 00199.5000 ', ' rub ');

        self::assertSame('199.5', $money->amount);
        self::assertSame('RUB', $money->currency);
        self::assertSame('199.5 RUB', (string) $money);
    }

    public function testCreatesFromMinorUnitsAndConvertsBack(): void
    {
        $money = Money::fromMinorUnits(19950, 'RUB', 2);

        self::assertSame('199.5', $money->amount);
        self::assertSame('199.50', $money->format(2));
        self::assertSame(19950, $money->toMinorUnits(2));
    }

    public function testCreatesTelegramStars(): void
    {
        $stars = Money::ofStars(250);

        self::assertSame('250', $stars->amount);
        self::assertSame('XTR', $stars->currency);
        self::assertSame(250, $stars->toInt());
        self::assertTrue($stars->isWhole());
    }

    public function testThrowsOnFractionalPartWhenConvertingToInt(): void
    {
        $money = new Money('10.5', 'XTR');

        $this->expectException(InvalidArgumentException::class);
        $money->toInt();
    }

    public function testThrowsOnExcessivePrecisionForMinorUnits(): void
    {
        $money = new Money('199.555', 'RUB');

        $this->expectException(InvalidArgumentException::class);
        $money->toMinorUnits(2);
    }

    public function testEqualsComparesMathematically(): void
    {
        $a = new Money('100.50', 'USDT');
        $b = new Money('100.5', 'usdt');
        $c = new Money('100.51', 'USDT');

        self::assertTrue($a->equals($b));
        self::assertFalse($a->equals($c));
    }

    #[DataProvider('invalidAmountsProvider')]
    public function testRejectsInvalidAmounts(string|int $invalidAmount): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Money($invalidAmount, 'RUB');
    }

    /**
     * @return iterable<string, array{string|int}>
     */
    public static function invalidAmountsProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-10.50'];
        yield 'scientific notation' => ['1e-5'];
        yield 'letters' => ['100abc'];
        yield 'empty' => [''];
    }
}
