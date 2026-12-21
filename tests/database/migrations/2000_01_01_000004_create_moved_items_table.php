<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A table its module has moved to UUIDv7 (Database\UidUpgrade): uid 36 wide, the old ULID kept. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moved_items', function (Blueprint $table) {
            $table->id();
            $table->char('uid', 36)->unique();
            $table->char('legacy_uid', 26)->nullable();
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moved_items');
    }
};
