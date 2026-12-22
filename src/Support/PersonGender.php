<?php

namespace Iquesters\Foundation\Support;

/**
 * A person's own gender, kept in their profile only when they say so, for prefilling a form.
 *
 * A form that asks it (event registration, membership, donation) adds fields() under its
 * gender field: a tick box, "Save my gender to my profile…", shown only while nothing is
 * saved. values() fills the form in, saveFrom() keeps the answer once the form is accepted.
 * Only the person's own: never a guest's, nor one an admin types for them.
 *
 *     'fields' => [$gender, ...PersonGender::fields()],
 *     $prefill += PersonGender::values($request->user(), ['male', 'female', 'other']);
 *     PersonGender::saveFrom($request->user(), $validated);
 *
 * Where it is kept is user-management's (Settings → Gender); without it nothing is offered.
 */
class PersonGender
{
    /** The master data list (see MasterList), and what it starts with. */
    public const LIST = 'gender';

    public const OPTIONS = ['male' => 'Male', 'female' => 'Female', 'other' => 'Other', self::NOT_SAID => 'Prefer not to say'];

    public const NOT_SAID = 'not_said';

    /** In a form's values: nothing is saved yet, so the tick box shows. */
    public const ASK = 'ask_gender';

    /** The tick box. */
    public const SAVE = 'save_gender';

    /** @var (callable(object): ?string)|null */
    private static $read = null;

    /** @var (callable(object, string): void)|null */
    private static $write = null;

    /** Where a person's gender is kept (user-management registers this). */
    public static function storedUsing(?callable $read, ?callable $write): void
    {
        self::$read = $read;
        self::$write = $write;
    }

    /** The gender they saved in their profile, or null. */
    public static function real(?object $user): ?string
    {
        if (! $user || self::$read === null) {
            return null;
        }
        try {
            $gender = call_user_func(self::$read, $user);
        } catch (\Throwable $e) {
            return null;
        }

        return in_array($gender, MasterList::keys(self::LIST), true) ? $gender : null;
    }

    /**
     * The tick box, for right after a form's own gender field.
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(): array
    {
        return [
            ['id' => self::ASK, 'type' => 'hidden'],
            [
                'id' => self::SAVE,
                'label' => 'Save my gender to my profile and fill it in next time',
                'type' => 'checkbox',
                'showWhen' => ['field' => self::ASK, 'equals' => true],
            ],
        ];
    }

    /**
     * A form's values: the saved gender (when the form offers it), or that the tick box shows.
     *
     * @param  array<int, string>  $offered  the values the form's gender field has
     * @return array<string, mixed>
     */
    public static function values(?object $user, array $offered): array
    {
        if (! $user || self::$read === null || self::$write === null) {
            return [];
        }
        $saved = self::real($user);
        if ($saved === null) {
            return [self::ASK => true];
        }

        return in_array($saved, $offered, true) ? ['gender' => $saved] : [];
    }

    /**
     * After the form was accepted: keep the gender given, when they ticked the box. What went
     * wrong here never fails the form itself.
     *
     * @param  array<string, mixed>  $input
     */
    public static function saveFrom(?object $user, array $input): void
    {
        $gender = $input['gender'] ?? null;
        if (! $user || self::$write === null || ! is_string($gender) || ! in_array($gender, MasterList::keys(self::LIST), true)
            || ! filter_var($input[self::SAVE] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        try {
            call_user_func(self::$write, $user, $gender);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
