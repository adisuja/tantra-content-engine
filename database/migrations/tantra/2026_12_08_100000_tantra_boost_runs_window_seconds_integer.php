<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// tantra: a boost run now spreads over up to 36 hours (human timing, 2026-12-08), past a small integer's range.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tantra_boost_runs', function (Blueprint $table) {
            $table->unsignedInteger('window_seconds')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tantra_boost_runs', function (Blueprint $table) {
            $table->unsignedSmallInteger('window_seconds')->nullable()->change();
        });
    }
};
