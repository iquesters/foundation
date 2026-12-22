<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The activity log: who did what, when (Activity\ActivityLog). An entry is never edited.
 * What changed ("old.status", "new.status"), other details, and the IP address and device
 * are its metas, so the last two can be deleted earlier.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('activities')) {
            Schema::create('activities', function (Blueprint $table) {
                $table->id();
                $table->char('uid', 36)->unique();
                // "event.checked_in": the module and what was done (ActivityLog::actions()).
                $table->string('action', 100);
                // Who, and in which role then: super-admin, org-admin, user, system.
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('role', 30)->nullable();
                // The record: its table and uid (or id, without one).
                $table->string('record_type', 64)->nullable();
                $table->string('record_uid', 36)->nullable();
                // No foreign key: foundation doesn't have the organisations.
                $table->unsignedBigInteger('organisation_id')->nullable();
                // app, website, host, api, job, console
                $table->string('source', 20)->nullable();
                $table->string('request_id', 64)->nullable();
                $table->string('status', 20)->default('active');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'created_at']);
                $table->index(['organisation_id', 'created_at']);
                $table->index(['record_type', 'record_uid', 'created_at']);
                $table->index(['action', 'created_at']);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('activity_metas')) {
            Schema::create('activity_metas', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ref_parent')->constrained('activities')->cascadeOnDelete();
                $table->string('meta_key');
                $table->longText('meta_value')->nullable();
                $table->string('status')->default('active');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['ref_parent', 'meta_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_metas');
        Schema::dropIfExists('activities');
    }
};
