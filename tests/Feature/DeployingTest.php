<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\Artisan;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Tests\TestCase;

class DeployingTest extends TestCase
{
    protected function tearDown(): void
    {
        @unlink(storage_path('app/deploying'));
        Deploying::finishFirst('test', 'test payments', fn () => 0);
        Deploying::whenOver('test', fn () => null);
        parent::tearDown();
    }

    public function test_a_new_version_waits_for_what_is_going_on_and_time_stands_still(): void
    {
        $this->freezeSecond();
        $going = 2;
        $moved = null;
        Deploying::finishFirst('test', 'test payments', function () use (&$going) { return $going; });
        Deploying::whenOver('test', function (int $seconds) use (&$moved) { $moved = $seconds; });
        $started = now();

        $this->artisan('deploy:pause')->assertSuccessful();
        $this->travel(90)->seconds();
        $this->artisan('deploy:pause')->assertSuccessful(); // again: the first start stays

        $this->assertTrue(Deploying::on());
        $this->assertTrue(Deploying::clock()->eq($started));
        $this->assertSame('waiting 2 test payments', $this->remaining());
        $going = 0;
        $this->assertSame('none', $this->remaining());

        $this->artisan('deploy:resume')->assertSuccessful();
        $this->assertSame(90, $moved);
        $this->assertFalse(Deploying::on());
        $this->assertTrue(Deploying::clock()->eq(now()));

        $moved = null;
        $this->artisan('deploy:resume')->assertSuccessful(); // not paused: nothing moves
        $this->assertNull($moved);
    }

    public function test_it_stays_paused_when_opening_again_fails(): void
    {
        Deploying::whenOver('test', fn () => throw new \RuntimeException('No'));
        Deploying::pause();

        try {
            Deploying::resume();
            $this->fail('It should have failed.');
        } catch (\RuntimeException) {
            $this->assertTrue(Deploying::on());
        }
    }

    public function test_work_that_must_not_be_cut_off_counts_until_it_is_done_or_its_process_ended(): void
    {
        $answer = Deploying::work('member imports', function () {
            $this->assertSame('waiting 1 member imports', $this->remaining());
            Deploying::work('member imports', fn () => $this->assertSame('waiting 2 member imports', $this->remaining()));

            return 'done';
        });
        $this->assertSame('done', $answer);
        $this->assertSame('none', $this->remaining());

        try {
            Deploying::work('member imports', fn () => throw new \RuntimeException('No'));
        } catch (\RuntimeException) {
        }
        $this->assertSame('none', $this->remaining());

        // Another process, ended in the middle: its lock is gone, so nothing waits for it.
        $code = 'require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).'; $app = new Illuminate\Foundation\Application(sys_get_temp_dir()); $app->useStoragePath('.var_export(storage_path(), true).'); Iquesters\Foundation\Support\Deploying::work("member imports", function () { echo "going"; sleep(20); });';
        $process = new Process([PHP_BINARY, '-r', $code]);
        $process->start();
        $process->waitUntil(fn ($type, $output) => str_contains($output, 'going'));
        $this->assertSame('waiting 1 member imports', $this->remaining());
        $process->stop(0);
        $this->assertSame('none', $this->remaining());
        array_map('unlink', glob(storage_path('app/working').'/*.lock') ?: []);
    }

    public function test_jobs_stay_in_the_queue_meanwhile(): void
    {
        $asked = fn () => Event::until(new Looping('database', 'default'));
        $this->assertNotFalse($asked());
        Deploying::pause();
        $this->assertFalse($asked());
        Deploying::resume();
        $this->assertNotFalse($asked());
    }

    private function remaining(): string
    {
        Artisan::call('deploy:remaining');

        return trim(Artisan::output());
    }
}
