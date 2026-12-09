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
        if (Schema::hasTable('billing_transactions') && !Schema::hasColumn('billing_transactions', 'payment_method_type')) {
            Schema::table('billing_transactions', function (Blueprint $table): void {
                $table->string('payment_method_type', 20)->default('CARD')->after('purpose');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('billing_transactions') && Schema::hasColumn('billing_transactions', 'payment_method_type')) {
            Schema::table('billing_transactions', function (Blueprint $table): void {
                $table->dropColumn('payment_method_type');
            });
        }
    }
};
