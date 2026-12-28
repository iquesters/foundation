<?php

namespace Iquesters\Foundation\Services\Records;

use RuntimeException;

/**
 * A save the rules refuse, for a reason the page has to know (RecordRules::prepare()): 409, with
 * the reason as "code" and $data next to it in the answer's errors. Nothing is saved.
 *
 *     throw new RecordRefused('The agenda changed meanwhile.', 'changed', ['agenda' => $agendaNow]);
 */
final class RecordRefused extends RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(string $message, public readonly string $reason, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
