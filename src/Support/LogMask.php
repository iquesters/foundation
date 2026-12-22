<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * Keeps personal data and secrets out of the log, at every level (Loggable and LogProcessor
 * run each line through it): emails and mobile numbers are shortened, passwords, tokens and one-time
 * codes are never written, a model is written as its name and id, a database error without
 * the values that were being saved.
 */
final class LogMask
{
    public const HIDDEN = '***';

    private const MAX_DEPTH = 6;

    /** Never written, wherever the word is in the key ("new_password", "sanctum_token"). */
    private const SECRET = '/password|secret|token|authorization|cookie|credential|api_?key|\botp\b|otp_code|private_?key/i';

    private const PHONE = '/^(phone|mobile|whatsapp|contact_number|telephone)(_number|_no)?$|_(phone|mobile)$/i';

    /** r***@gmail.com; +91******3210; ******3210 */
    public static function text(string $text): string
    {
        if (str_contains($text, 'SQLSTATE[')) {
            // "… SQL: insert into `users` (`name`) values (Rahul))" → "… values …"
            // The values end where the error's place or its trace starts, else with the text.
            $text = preg_replace('/(SQL: .*?\b(?:values|set|where)\b).*?(?=\)? (?:at|in) (?:[A-Z]:)?[\\\\\/][^\n]*?\.php:\d+|\n(?:\[stacktrace\]|Stack trace:|#0 )|\z)/is', '$1 …', $text)
                ?? '(database error; its text could not be masked)';
            $text = preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '***' for key", $text) ?? $text;
        }
        // An Indian mobile without its country code; not a part of a longer number or an id.
        $text = preg_replace('/(?<![A-Za-z0-9_.+\-])[6-9]\d{5}(\d{4})(?![A-Za-z0-9_\-])/', '******$1', $text) ?? $text;
        $text = preg_replace('/([A-Za-z0-9])[A-Za-z0-9._%+\-]*@([A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+)/', '$1***@$2', $text) ?? $text;

        return preg_replace('/\+(\d{2})\d{4,9}(\d{4})(?!\d)/', '+$1******$2', $text) ?? $text;
    }

    /** What goes with a line: ['user_id' => 5, 'email' => 'r***@gmail.com']. */
    public static function context(array $context, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['…'];
        }

        foreach ($context as $key => $value) {
            $context[$key] = match (true) {
                is_string($key) && self::secret($key, $value) => self::HIDDEN,
                is_string($key) && is_scalar($value) && preg_match(self::PHONE, $key) === 1 => self::phone((string) $value),
                is_string($value) => self::text($value),
                is_array($value) => self::context($value, $depth + 1),
                $value instanceof Model => class_basename($value).'#'.$value->getKey(),
                $value instanceof \Throwable => self::exception($value),
                default => $value,
            };
        }

        return $context;
    }

    /**
     * What a person sent (a request's body or query): the fields and what kind of answer each
     * holds, never the answer itself. Yes/no, empty values and record ids stay readable.
     */
    public static function input(array $input, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['…'];
        }

        foreach ($input as $key => $value) {
            $input[$key] = match (true) {
                is_string($key) && self::secret($key, $value) => self::HIDDEN,
                is_array($value) => self::input($value, $depth + 1),
                is_bool($value), $value === null, $value === '' => $value,
                is_string($value) && Uid::is($value) => $value,
                is_int($value), is_float($value) => '(number)',
                is_string($value) => '(text, '.mb_strlen($value).')',
                default => '('.get_debug_type($value).')',
            };
        }

        return $input;
    }

    /** An error as Laravel writes it (class, message, place, trace), its message masked. */
    public static function exception(\Throwable $e): string
    {
        $lines = [];
        for ($at = $e, $level = 0; $at && $level < self::MAX_DEPTH; $at = $at->getPrevious(), $level++) {
            $lines[] = ($level ? '[previous exception] ' : '').'[object] ('.$at::class."(code: {$at->getCode()}): "
                .self::message($at)." at {$at->getFile()}:{$at->getLine()})";
        }

        return implode("\n", $lines)."\n[stacktrace]\n".self::text($e->getTraceAsString());
    }

    private static function message(\Throwable $e): string
    {
        // The statement with its question marks, never with the values.
        return $e instanceof QueryException && $e->getPrevious()
            ? self::text($e->getPrevious()->getMessage()).' (statement: '.$e->getSql().')'
            : self::text($e->getMessage());
    }

    private static function secret(string $key, mixed $value): bool
    {
        return $value !== null && ! is_bool($value) && preg_match(self::SECRET, $key) === 1;
    }

    private static function phone(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value);

        return strlen($digits) < 6 ? $value : '******'.substr($digits, -4);
    }
}
