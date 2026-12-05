<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * 数量运算：统一使用 bcmath，保留 3 位小数，避免浮点误差。
 */
final class Quantity
{
    private const SCALE = 3;

    /**
     * @return numeric-string
     */
    public static function normalize(string|int|float $value): string
    {
        return bcadd(self::stringify($value), '0', self::SCALE);
    }

    /**
     * @return numeric-string
     */
    public static function add(string $left, string $right): string
    {
        return bcadd(self::normalize($left), self::normalize($right), self::SCALE);
    }

    /**
     * @return numeric-string
     */
    public static function sub(string $left, string $right): string
    {
        return bcsub(self::normalize($left), self::normalize($right), self::SCALE);
    }

    /**
     * @return numeric-string
     */
    public static function negate(string $value): string
    {
        return bcsub('0', self::normalize($value), self::SCALE);
    }

    public static function compare(string $left, string $right): int
    {
        return bccomp(self::normalize($left), self::normalize($right), self::SCALE);
    }

    public static function isPositive(string $value): bool
    {
        return self::compare($value, '0') > 0;
    }

    public static function isNegative(string $value): bool
    {
        return self::compare($value, '0') < 0;
    }

    /**
     * @return numeric-string
     */
    private static function stringify(string|int|float $value): string
    {
        $string = is_float($value)
            ? number_format($value, self::SCALE, '.', '')
            : (string) $value;

        if (! is_numeric($string)) {
            throw new InvalidArgumentException('数量必须是数字');
        }

        return $string;
    }
}
