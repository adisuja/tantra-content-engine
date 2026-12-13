<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// tantra: Zernio P3. Billable Zernio reads the Engine makes for Insights (X post reads, meter x_read), one row per post per
// day, kept until the CRM takes them as credit charges (App\Tantra\Zernio\Analytics\ZernioUsage).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tantra_zernio_usage', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id')->index();
            $table->uuid('social_account_id');
            $table->string('zernio_account_id', 64);
            $table->string('meter', 40);
            $table->string('ref', 191);
            $table->date('day');
            $table->unsignedInteger('units')->default(1);
            $table->timestamp('reported_at')->nullable()->index();
            $table->timestamp('created_at')->nullable();
            $table->unique(['meter', 'social_account_id', 'ref', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tantra_zernio_usage');
    }
};
