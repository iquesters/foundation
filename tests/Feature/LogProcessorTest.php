<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Support\LogMask;
use Iquesters\Foundation\Support\LogProcessor;
use Iquesters\Foundation\Tests\TestCase;

/** What every log line gets, also those the modules don't write themselves. */
class LogProcessorTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/log-processor-'.uniqid().'.log';
        config([
            'logging.default' => 'stack',
            'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['one']],
            'logging.channels.one' => ['driver' => 'single', 'path' => $this->file, 'level' => 'debug'],
        ]);
        app('log')->forgetChannel('stack');
        app('log')->forgetChannel('one');
    }

    protected function tearDown(): void
    {
        app('log')->forgetChannel('stack');
        app('log')->forgetChannel('one');
        File::delete($this->file);
        parent::tearDown();
    }

    public function test_a_crash_is_logged_without_the_values_being_saved(): void
    {
        Route::middleware('web')->get('/crash', fn () => DB::table('no_such_table')->insert(['name' => 'Rahul Sen', 'email' => 'rahul@gmail.com', 'phone' => '9876543210']));
        $this->get('/crash')->assertStatus(500);

        $log = $this->log();
        $this->assertStringContainsString('no_such_table', $log);
        $this->assertStringContainsString('[stacktrace]', $log);
        $this->assertStringContainsString('LogProcessorTest.php', $log);
        $this->assertStringContainsString('values (?, ?, ?)', $log);
        foreach (['Rahul', 'rahul@gmail.com', '9876543210'] as $personal) {
            $this->assertStringNotContainsString($personal, $log);
        }
    }

    public function test_a_page_has_an_id_on_its_lines_and_in_its_answer_with_the_person(): void
    {
        Route::middleware('web')->get('/page', function () {
            Log::info('Something done');

            return 'ok';
        });
        $user = $this->makeUser();

        $id = $this->actingAs($user)->get('/page')->assertOk()->headers->get('X-Request-ID');
        $this->assertMatchesRegularExpression('/^req_\d+_\w{8}$/', $id);
        $this->assertStringContainsString('{"request_id":"'.$id.'","user_id":'.$user->id.'}', $this->log());

        // A caller's own id is kept, but not one that could forge a log line.
        $this->assertSame('site-12345678', $this->get('/page', ['X-Request-ID' => 'site-12345678'])->headers->get('X-Request-ID'));
        $this->assertStringStartsWith('req_', $this->get('/page', ['X-Request-ID' => 'a forged "line"'])->headers->get('X-Request-ID'));
    }

    public function test_a_job_carries_the_request_and_the_person_who_started_it(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        Context::add('request_id', 'req_1_abcdefgh');

        $payload = Context::dehydrate();
        auth()->forgetGuards();
        Context::hydrate($payload);
        Log::info('In the job');

        $this->assertNull(LogProcessor::userId());
        $this->assertStringContainsString('"request_id":"req_1_abcdefgh"', $this->log());
        $this->assertStringContainsString('"user_id":'.$user->id, $this->log());
    }

    public function test_text_is_masked_but_ids_and_times_stay_readable(): void
    {
        $this->assertSame('Call ******3210 or r***@gmail.com', LogMask::text('Call 9876543210 or rahul@gmail.com'));
        foreach (['req_1766380000_abcdefgh', '1766380000', '019b4c5e-7a10-7000-8000-987654321012', 'UTR 987654321012'] as $kept) {
            $this->assertSame($kept, LogMask::text($kept));
        }
        $error = "SQLSTATE[23000]: Duplicate entry 'x-1' for key 'users_email' (Connection: mysql, SQL: insert into `users` (`name`) values (Rahul (Sen)))";
        $this->assertStringNotContainsString('Rahul', LogMask::text($error));
        $this->assertStringNotContainsString('x-1', LogMask::text($error));
        $this->assertStringContainsString('users_email', LogMask::text($error));

        // An error written as text, one inside the other: no value of either, both traces stay.
        $whole = "PDOException: SQLSTATE[23000]: failed in D:\\app\\a.php:5\nStack trace:\n#0 {main}\n\nNext QueryException: SQLSTATE[23000]: failed (SQL: update `users` set `name` = Rahul (at home) in\nPune where `id` = 5) in /app/b.php:9\nStack trace:\n#0 /app/c.php(3)\n#1 {main}";
        $masked = LogMask::text($whole);
        $this->assertStringNotContainsString('Rahul', $masked);
        $this->assertStringNotContainsString('Pune', $masked);
        $this->assertStringContainsString('/app/b.php:9', $masked);
        $this->assertStringContainsString('#1 {main}', $masked);
        $this->assertSame($masked, LogMask::text($masked));
    }

    private function log(): string
    {
        return File::exists($this->file) ? File::get($this->file) : '';
    }

    public function test_the_log_level_setting_leaves_an_errors_only_file_alone(): void
    {
        $all = new \Monolog\Handler\StreamHandler('php://memory', \Monolog\Level::Info);
        $errors = new \Monolog\Handler\StreamHandler('php://memory', \Monolog\Level::Error);
        \Illuminate\Support\Facades\Log::getLogger()->setHandlers([$all, $errors]);
        $apply = new \ReflectionMethod(\Iquesters\Foundation\Support\LogLevel::class, 'applyToLogFile');

        $apply->invoke(null, 'debug');
        $this->assertSame([\Monolog\Level::Debug, \Monolog\Level::Error], [$all->getLevel(), $errors->getLevel()]);
        $apply->invoke(null, null);
        $this->assertSame([\Monolog\Level::Info, \Monolog\Level::Error], [$all->getLevel(), $errors->getLevel()]);
    }
}
