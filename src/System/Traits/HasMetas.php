<?php

namespace Iquesters\Foundation\System\Traits;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\EntityDefinitions;

/**
 * The added fields of a record ({table}_metas: ref_parent, meta_key, meta_value): fields an
 * admin or organiser adds without a release. A field the module itself knows is a column,
 * and a list of things is a table of its own (docs/developer/data-pattern.md).
 *
 * The model has the relation metas(). getMeta()/setMeta() and getMetaValue()/setMetaValue()
 * are the same; new code uses the short names.
 *
 * A row whose status is inactive or deleted counts as not there. A value that isn't of the
 * type the entity definition gives the key (meta_fields) is saved, with a warning in the log.
 */
trait HasMetas
{
    use Loggable;

    public function getMeta(string $key, mixed $default = null): mixed
    {
        // Loaded with the record (one query for a whole list): no query here.
        $metas = $this->relationLoaded('metas')
            ? $this->metas
            : $this->metas()->where('meta_key', $key)->whereNotNull('status')->get();
        $meta = $metas->first(fn ($m) => $m->meta_key === $key && ! self::metaOff($m));

        return $meta?->meta_value ?? $default;
    }

    /** @param int|null $userId who sets it; left out: the signed-in person, else the system */
    public function setMeta(string $key, mixed $value, ?int $userId = null): Model
    {
        $value = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => $value,
        };
        if (! EntityDefinitions::metaFits($this->getTable(), $key, $value)) {
            static::logWarning('Meta value is not of the type its definition says', ['table' => $this->getTable(), 'key' => $key]);
        }

        $meta = $this->metas()->firstOrNew(['meta_key' => $key]);
        $meta->fill(['meta_value' => $value, 'status' => 'active']);
        // Nobody signed in: the system (Support\Author).
        $meta->updated_by = $userId ??= Author::current();
        if (! $meta->exists) {
            $meta->created_by = $userId;
        }
        $meta->save();
        $this->unsetRelation('metas');

        return $meta;
    }

    /** @param array<string, mixed> $values meta_key => value */
    public function setMetas(array $values, ?int $userId = null): void
    {
        foreach ($values as $key => $value) {
            $this->setMeta((string) $key, $value, $userId);
        }
    }

    public function removeMeta(string $key): void
    {
        $this->metas()->where('meta_key', $key)->delete();
        $this->unsetRelation('metas');
    }

    /** @return array<string, string|null> meta_key => value */
    public function metaValues(): array
    {
        return $this->metas()->whereNotNull('status')->get()->reject(self::metaOff(...))->pluck('meta_value', 'meta_key')->all();
    }

    /** Compared here and not in the query: the column holds the word, or in newer tables an id that its model turns into the word. */
    private static function metaOff(Model $meta): bool
    {
        return in_array($meta->getAttribute('status'), ['inactive', 'deleted'], true);
    }

    public function getMetaValue(string $key, mixed $default = null): mixed
    {
        return $this->getMeta($key, $default);
    }

    public function setMetaValue(string $key, mixed $value, ?int $userId = null): Model
    {
        return $this->setMeta($key, $value, $userId);
    }
}
