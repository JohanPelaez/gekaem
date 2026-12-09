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
        Schema::table('tenants', function (Blueprint $table): void {
            if (!Schema::hasColumn('tenants', 'payment_retry_count')) {
                $table->unsignedTinyInteger('payment_retry_count')->default(0)->after('payment_gateway');
            }

            if (!Schema::hasColumn('tenants', 'last_payment_attempt_at')) {
                $table->timestamp('last_payment_attempt_at')->nullable()->after('payment_retry_count');
            }

            if (!Schema::hasColumn('tenants', 'past_due_since')) {
                $table->timestamp('past_due_since')->nullable()->after('last_payment_attempt_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['payment_retry_count', 'last_payment_attempt_at', 'past_due_since'],
                fn (string $col): bool => Schema::hasColumn('tenants', $col)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
