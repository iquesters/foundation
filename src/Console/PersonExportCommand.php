<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\PersonalData;
use Iquesters\Foundation\Support\UserModel;

/**
 * Everything kept about one person, as one JSON file in private storage: for a person who
 * asks for their data, or an official request. That it was made is in the activity log.
 */
class PersonExportCommand extends Command
{
    protected $signature = 'person:export {person : The user\'s uid, id or email}';

    protected $description = 'Save everything kept about one person as a JSON file (storage/app/private/person-exports)';

    public function handle(PersonalData $data): int
    {
        $model = UserModel::name();
        $person = (string) $this->argument('person');
        $user = $model::query()->where('email', $person)->first()
            ?? (Schema::hasColumn((new $model)->getTable(), 'uid') ? $model::query()->where('uid', $person)->first() : null)
            ?? (ctype_digit($person) ? $model::query()->find((int) $person) : null);
        if (! $user) {
            $this->error('Nobody with that uid, id or email.');

            return self::FAILURE;
        }

        $path = 'person-exports/'.($user->uid ?? $user->getKey()).'-'.now()->format('Y-m-d-His').'.json';
        $content = ['made_at' => now()->toIso8601String(), 'person' => $user->uid ?? $user->getKey(), 'data' => $data->of((int) $user->getKey())];
        Storage::disk('local')->put($path, json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        ActivityLog::record('foundation.person_exported', $user);

        $this->info('Saved: '.Storage::disk('local')->path($path));
        $this->line('Delete the file once it was handed over.');

        return self::SUCCESS;
    }
}
