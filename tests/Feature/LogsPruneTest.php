<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\File;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Tests\TestCase;

/** Log files are deleted after the days set by the super-admin (logs:prune). */
class LogsPruneTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = str_replace('\\', '/', sys_get_temp_dir()).'/logs-prune-'.uniqid();
        File::ensureDirectoryExists($this->folder.'/app/logs');
        File::ensureDirectoryExists($this->folder.'/web');
        $this->app->useStoragePath($this->folder.'/app');
        config(['foundation.log_prune_dirs' => $this->folder.'/web, relative/folder, /']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_only_log_files_older_than_the_setting_are_deleted(): void
    {
        $this->file('app/logs/laravel-old.log', 181);
        $this->file('app/logs/laravel-new.log', 179);
        $this->file('app/logs/notes.txt', 900);
        $this->file('web/access-old.log.gz', 181);
        $this->file('web/access.log', 0);

        $this->artisan('logs:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertFileExists($this->folder.'/app/logs/laravel-old.log');

        $this->artisan('logs:prune')->assertSuccessful();
        $this->assertSame(['app/logs/laravel-new.log', 'app/logs/notes.txt', 'web/access.log'], $this->files());
    }

    public function test_the_number_of_days_is_the_admins_and_0_keeps_everything(): void
    {
        $this->file('app/logs/a.log', 400);
        $this->file('app/logs/b.log', 40);

        $this->days(0);
        $this->artisan('logs:prune')->assertSuccessful();
        $this->assertCount(2, $this->files());

        $this->days(30);
        $this->artisan('logs:prune')->assertSuccessful();
        $this->assertSame([], $this->files());
    }

    private function days(int $days): void
    {
        ConfProvider::from(Module::FOUNDATION)->update(['log_keep_days' => $days]);
        ConfProvider::forget();
    }

    private function file(string $name, int $daysOld): void
    {
        File::put($this->folder.'/'.$name, 'x');
        touch($this->folder.'/'.$name, now()->subDays($daysOld)->getTimestamp());
    }

    /** @return array<int, string> */
    private function files(): array
    {
        $files = array_map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()), File::allFiles($this->folder));
        sort($files);

        return $files;
    }
}
