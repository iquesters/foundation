<?php

namespace Iquesters\Foundation\Tests\Unit;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LogLevel;
use Iquesters\Foundation\Support\LogMask;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Foundation\Tests\TestCase;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

/** The setting log_level (debug lines stay in the code, off on live) and what never reaches the log. */
class LogLevelTest extends TestCase
{
    /** @var array<int, string> */
    private array $levels = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->levels[] = $e->level;
        });
    }

    public function test_debug_lines_follow_app_debug_by_default(): void
    {
        $this->assertSame(['info', 'error'], $this->written(debug: false));
        $this->assertSame(['debug', 'info', 'error'], $this->written(debug: true));
    }

    public function test_the_setting_wins_over_app_debug(): void
    {
        $this->assertSame(['error'], $this->written(debug: true, setting: 'error'));
        $this->assertSame(['debug', 'info', 'error'], $this->written(debug: false, setting: 'debug'));
        $this->assertSame(['info', 'error'], $this->written(debug: false, setting: 'auto'));
    }

    public function test_started_and_completed_lines_are_debug(): void
    {
        config(['app.debug' => false]);
        ConfProvider::forget();
        $this->levels = [];
        LogLevelSubject::timed();
        $this->assertSame([], $this->levels);
    }

    public function test_a_level_chosen_by_hand_opens_the_log_file_and_auto_restores_it(): void
    {
        $file = storage_path('logs/log-level-test.log');
        config(['logging.default' => 'level_test', 'logging.channels.level_test' => ['driver' => 'single', 'path' => $file, 'level' => 'info']]);
        $handler = fn () => collect(Log::channel('level_test')->getLogger()->getHandlers())->first(fn ($h) => $h instanceof StreamHandler);

        try {
            $this->written(debug: false, setting: 'debug');
            $this->assertSame(Level::Debug, $handler()->getLevel());
            $this->written(debug: false, setting: 'auto');
            $this->assertSame(Level::Info, $handler()->getLevel());
        } finally {
            $handler()->close();
            @unlink($file);
        }
    }

    public function test_personal_data_and_secrets_are_masked(): void
    {
        $this->assertSame('Sent to r***@gmail.com and +91******3210', LogMask::text('Sent to rahul.das@gmail.com and +919876543210'));
        $this->assertSame('Order SLR-2627-0001, 2026-12-22 10:15', LogMask::text('Order SLR-2627-0001, 2026-12-22 10:15'));

        $this->assertSame([
            'user_id' => 5,
            'email' => 'r***@gmail.com',
            'phone' => '******3210',
            'password' => '***',
            'sanctum_token' => '***',
            'has_token' => true,
            'code' => 'EARLY10',
            'nested' => ['buyer_phone' => '******3210'],
        ], LogMask::context([
            'user_id' => 5,
            'email' => 'rahul@example.com',
            'phone' => '98765 43210',
            'password' => 'secret1',
            'sanctum_token' => '1|abc',
            'has_token' => true,
            'code' => 'EARLY10',
            'nested' => ['buyer_phone' => '9876543210'],
        ]));
    }

    public function test_what_a_person_sent_is_written_without_the_answers(): void
    {
        $this->assertSame(
            ['name' => '(text, 9)', 'code' => '(text, 6)', 'veg' => '(number)', 'agree' => true, 'note' => null, 'people' => [['email' => '(text, 15)']], 'password' => '***'],
            LogMask::input(['name' => 'Rahul Das', 'code' => '123456', 'veg' => 2, 'agree' => true, 'note' => null, 'people' => [['email' => 'rahul@example.com']], 'password' => 'x']),
        );
    }

    /** @return array<int, string> the levels written */
    private function written(bool $debug, string $setting = 'auto'): array
    {
        config(['app.debug' => $debug]);
        ConfProvider::from(Module::FOUNDATION)->update(['log_level' => $setting]);
        ConfProvider::forget();
        LogLevel::current();
        $this->levels = [];
        LogLevelSubject::lines();

        return $this->levels;
    }
}

class LogLevelSubject
{
    use Loggable;

    public static function lines(): void
    {
        static::logDebug('details');
        static::logInfo('done');
        static::logError('failed');
    }

    public static function timed(): void
    {
        static::logMethodStart();
        static::logMethodEnd();
    }
}
