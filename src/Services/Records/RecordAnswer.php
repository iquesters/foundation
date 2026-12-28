<?php

namespace Iquesters\Foundation\Services\Records;

/**
 * What a save answers, with the message people read. RecordRules::saved() returns one to say it in
 * its own words; a form shows that message:
 *
 *     return new RecordAnswer(['uid' => $record->uid], 'Room saved.');
 */
final class RecordAnswer
{
    public function __construct(public readonly mixed $data, public readonly string $message) {}

    /** The rules' own answer, or its data with the usual message. */
    public static function of(mixed $answer, string $message): self
    {
        return $answer instanceof self ? $answer : new self($answer, $message);
    }
}
