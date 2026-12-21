<?php

namespace Iquesters\Foundation\Reporting;

/** Amounts and counts as people read them, the same in reports and on dashboards. */
final class Format
{
    public static function value(mixed $value, string $type = 'number', string $currency = 'INR'): string
    {
        return $type === 'money' ? self::money($value, $currency) : self::number($value);
    }

    /** "₹1,900", "₹585.84", "-₹14.16". */
    public static function money(mixed $amount, string $currency = 'INR'): string
    {
        $amount = round((float) $amount, 2);

        return ($amount < 0 ? '-' : '').($currency === 'INR' ? '₹' : $currency.' ').self::number(abs($amount));
    }

    /** "1,900", "12.5". */
    public static function number(mixed $number): string
    {
        $number = round((float) $number, 2);

        return number_format($number, floor($number) == $number ? 0 : 2);
    }
}
