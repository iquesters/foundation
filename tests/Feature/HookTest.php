<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Tests\TestCase;

/** What happens in a module, heard by others (Support\Hook), and the messages it gives (Support\Messages). */
class HookTest extends TestCase
{
    private array $heard = [];

    private function listen(string $hook): void
    {
        Hook::listen($hook, function ($subject, array $data, string $name) use ($hook) {
            $this->heard[] = [$hook, $name, $subject, $data];
        });
    }

    public function test_a_listener_hears_its_hook_and_one_for_all_hears_every_hook(): void
    {
        $this->listen('hall.closed');
        $this->listen('*');
        Hook::fire('hall.closed', 'Hall 1', ['by' => 'organiser']);
        Hook::fire('hall.opened', 'Hall 2');

        $this->assertSame([
            ['hall.closed', 'hall.closed', 'Hall 1', ['by' => 'organiser']],
            ['*', 'hall.closed', 'Hall 1', ['by' => 'organiser']],
            ['*', 'hall.opened', 'Hall 2', []],
        ], $this->heard);
    }

    public function test_it_is_heard_once_the_change_is_saved_and_never_when_it_is_undone(): void
    {
        $this->listen('hall.closed');
        DB::transaction(function () {
            DB::transaction(fn () => Hook::fire('hall.closed', 'saved'));
            $this->assertSame([], $this->heard);
        });
        $this->assertCount(1, $this->heard);

        try {
            DB::transaction(function () {
                Hook::fire('hall.closed', 'undone');
                throw new \RuntimeException('refused');
            });
        } catch (\RuntimeException) {
        }
        $this->assertCount(1, $this->heard);
    }

    public function test_a_listener_that_fails_stops_neither_the_page_nor_the_others(): void
    {
        Log::spy();
        Hook::listen('hall.closed', fn () => throw new \RuntimeException('broken'));
        $this->listen('hall.closed');
        Hook::fire('hall.closed', 'Hall 1');
        $this->assertCount(1, $this->heard);
    }

    public function test_messages_are_found_by_their_hook_in_the_order_they_were_declared(): void
    {
        Messages::declare('hall.told', ['on' => 'hall.closed', 'label' => 'Closed']);
        Messages::declare('hall.both', ['on' => ['hall.closed', 'hall.opened'], 'module' => 'venue', 'default' => []]);
        Messages::declare('hall.sent_by_hand', []);

        $this->assertSame(['hall.told', 'hall.both'], array_keys(Messages::on('hall.closed')));
        $this->assertSame(['hall.both'], array_keys(Messages::on('hall.opened')));
        $this->assertSame(['hall', ['email'], false], [Messages::get('hall.told')['module'], Messages::get('hall.told')['default'], Messages::get('hall.told')['everyone']]);
        $this->assertSame(['venue', [], 'hall.both'], [Messages::get('hall.both')['module'], Messages::get('hall.both')['default'], Messages::get('hall.both')['label']]);
        $this->assertNull(Messages::get('hall.other'));
    }

    public function test_a_message_with_a_mistake_is_refused(): void
    {
        foreach ([['told', []], ['hall.told', ['subjekt' => 'x']]] as [$key, $message]) {
            try {
                Messages::declare($key, $message);
                $this->fail("{$key} was accepted");
            } catch (InvalidArgumentException) {
                $this->assertNull(Messages::get($key));
            }
        }
    }
}
