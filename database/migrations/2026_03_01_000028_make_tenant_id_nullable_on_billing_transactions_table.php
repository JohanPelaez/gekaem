<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('billing_transactions') && Schema::hasColumn('billing_transactions', 'tenant_id')) {
            Schema::table('billing_transactions', function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->nullable()->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Reversible only if no null tenant_id records exist; kept safe intentionally.
    }
};
