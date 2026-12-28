<?php

namespace Iquesters\Foundation\Support;

use InvalidArgumentException;

/**
 * The messages a module's people get, declared once in its service provider's boot():
 *
 *     Messages::declare('event.registration.cancelled_by_organiser', [
 *         'on' => 'event.registration.cancelled',                   // the hook (Support\Hook), or several
 *         'when' => fn ($r, array $data) => $data['by'] === 'organiser',
 *         'to' => fn ($r, array $data) => ['email' => …, 'phone' => …, 'name' => …, 'user_id' => …],
 *         'values' => fn ($r, array $data) => ['name' => …, 'event' => …],
 *         'module' => 'event',
 *         'label' => 'Registration cancelled (by the organiser)',
 *         'description' => 'An organiser cancelled someone\'s registration.',
 *         'variables' => ['name' => 'Name', 'event' => 'Event'],     // what the wording may use
 *         'sample' => ['name' => 'Rahul Sen', 'event' => 'Annual Meet'],
 *         'default' => ['email'],                                    // the channels that are on until an organisation changes them
 *         'email' => ['subject' => '…', 'body' => '…'],
 *         'short' => ['text' => '…', 'link' => '{{event_url}}'],     // one line, for every other channel
 *     ]);
 *
 * iquesters/notifications sends them. Without it nothing is sent and nothing breaks, so a module
 * needn't ask whether it is installed.
 */
final class Messages
{
    private const DEFAULTS = [
        'on' => [],
        // null: always.
        'when' => null,
        // One person, or a list of a few (e.g. the admins); null: the module sends it with Notifications::send().
        'to' => null,
        // To hundreds of people: "to" gives them one after another (a generator). Sent only through a queue.
        'everyone' => false,
        // Gets the person as its third argument.
        'values' => null,
        // Whose message it is (an id); null: the subject's organisation_id.
        'organisation' => null,
        // The record it is about; null: the subject.
        'ref' => null,
        'label' => '',
        'description' => '',
        'variables' => [],
        'sample' => [],
        'default' => ['email'],
        // Channels we recommend, marked so on the settings screen.
        'recommended' => [],
        'email' => [],
        'short' => [],
        // Can't be switched off.
        'required' => false,
        // The app's own message, not an organisation's.
        'platform' => false,
        // Variables never kept in the log.
        'secret' => [],
    ];

    /** @var array<string, array<string, mixed>> */
    private array $messages = [];

    /** @param array<string, mixed> $message see DEFAULTS */
    public static function declare(string $key, array $message): void
    {
        if (! preg_match('/^[a-z][a-z0-9_-]*(\.[a-z0-9_-]+)+$/', $key)) {
            throw new InvalidArgumentException("Message \"{$key}\" must look like \"payment.rejected\".");
        }
        if ($unknown = array_diff_key($message, self::DEFAULTS, ['module' => 1])) {
            throw new InvalidArgumentException("Message \"{$key}\" has unknown settings: ".implode(', ', array_keys($unknown)).'.');
        }

        app(self::class)->messages[$key] = [
            ...self::DEFAULTS,
            'label' => $key,
            'module' => strtok($key, '.'),
            ...$message,
            'on' => array_values((array) ($message['on'] ?? [])),
            'key' => $key,
        ];
    }

    /** @return array<string, array<string, mixed>> by key, in the order they were declared */
    public static function all(): array
    {
        return app(self::class)->messages;
    }

    /** @return array<string, mixed>|null */
    public static function get(string $key): ?array
    {
        return app(self::class)->messages[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> the messages of a hook */
    public static function on(string $hook): array
    {
        return array_filter(app(self::class)->messages, fn (array $message) => in_array($hook, $message['on'], true));
    }
}
