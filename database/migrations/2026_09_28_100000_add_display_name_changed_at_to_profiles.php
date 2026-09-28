<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a profile's display name last actually changed. ADR 0007.
 *
 * ONE TIMESTAMP, AND EVERYTHING ELSE DERIVED FROM IT
 *
 * The rename policy needs two facts: when the profile was created, which
 * `created_at` already holds, and when the name last changed, which nothing
 * held until now. Whether that last change was the first-day correction or a
 * real change is not stored — it is whether the timestamp falls inside the
 * twenty-four hours after `created_at`. A flag or a counter beside it would be
 * a second copy of a fact the two timestamps already carry, and could disagree
 * with them.
 *
 * `updated_at` is not a substitute. It records that the row was written, and a
 * future column written for another reason would silently restart a member's
 * cooldown.
 *
 * NULL MEANS NEVER CHANGED, FOR EXISTING ROWS TOO
 *
 * No backfill. Every profile that exists before this migration has, as far as
 * the policy can know, never been renamed — and inventing a change time for it
 * would put members into a cooldown for a rename nobody recorded.
 *
 * NO PREVIOUS NAME IS KEPT
 *
 * Only when, never what. ADR 0007 forbids exposing previous names, and a column
 * that holds one is a column something eventually reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table): void {
            $table->timestampTz('display_name_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table): void {
            $table->dropColumn('display_name_changed_at');
        });
    }
};
