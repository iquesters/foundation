<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables by the newer rules, for the tests of statuses from master data, rules and history: a hall
 * with talks (has_many) and their metas, and a history of its own: a change with a row for each talk.
 * Their status is a number, the id of a master data row (so this runs after master_data is made).
 */
return new class extends Migration
{
    public function up(): void
    {
        $authors = function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        };

        Schema::create('halls', function (Blueprint $table) use ($authors) {
            $table->id();
            $table->char('uid', 36)->unique();
            $table->string('name');
            $authors($table);
        });

        Schema::create('talks', function (Blueprint $table) use ($authors) {
            $table->id();
            $table->char('uid', 36)->unique();
            $table->foreignId('hall_id')->constrained('halls')->cascadeOnDelete();
            $table->string('title');
            $table->string('speaker')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->foreignId('status')->nullable()->constrained('master_data')->restrictOnDelete();
            $authors($table);
        });

        Schema::create('talk_changes', function (Blueprint $table) use ($authors) {
            $table->id();
            $table->char('uid', 36)->unique();
            $table->foreignId('hall_id')->constrained('halls')->cascadeOnDelete();
            $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
            $authors($table);
        });

        Schema::create('talk_change_rows', function (Blueprint $table) use ($authors) {
            $table->id();
            $table->foreignId('change_id')->constrained('talk_changes')->cascadeOnDelete();
            $table->foreignId('talk_id')->constrained('talks')->cascadeOnDelete();
            $table->dateTime('before_starts_at')->nullable();
            $table->dateTime('after_starts_at')->nullable();
            $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
            $authors($table);
        });

        // The history of an organisation: only people of that one may write it.
        Schema::create('hall_runs', function (Blueprint $table) use ($authors) {
            $table->id();
            $table->char('uid', 36)->unique();
            $table->unsignedBigInteger('organisation_id');
            $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
            $authors($table);
        });

        foreach (['talk_metas' => 'talks', 'talk_change_metas' => 'talk_changes'] as $name => $of) {
            Schema::create($name, function (Blueprint $table) use ($authors, $of) {
                $table->id();
                $table->foreignId('ref_parent')->constrained($of)->cascadeOnDelete();
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $authors($table);
                $table->unique(['ref_parent', 'meta_key']);
            });
        }
    }

    public function down(): void
    {
        foreach (['hall_runs', 'talk_change_metas', 'talk_metas', 'talk_change_rows', 'talk_changes', 'talks', 'halls'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
