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
            if (!Schema::hasColumn('tenants', 'wompi_payment_source_id')) {
                $table->string('wompi_payment_source_id')->nullable()->after('payment_method_token');
            }
            if (!Schema::hasColumn('tenants', 'card_brand')) {
                $table->string('card_brand')->nullable();
            }
            if (!Schema::hasColumn('tenants', 'card_last_four')) {
                $table->string('card_last_four', 4)->nullable();
            }
            if (!Schema::hasColumn('tenants', 'card_exp_month')) {
                $table->string('card_exp_month', 2)->nullable()->after('card_last_four');
            }
            if (!Schema::hasColumn('tenants', 'card_exp_year')) {
                $table->string('card_exp_year', 4)->nullable()->after('card_exp_month');
            }
            if (!Schema::hasColumn('tenants', 'payment_gateway')) {
                $table->string('payment_gateway')->default('wompi')->after('card_exp_year');
            }
        });

        if (!Schema::hasTable('billing_transactions')) {
            Schema::create('billing_transactions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('reference')->unique();
                $table->string('wompi_transaction_id')->nullable()->index();
                $table->string('purpose');
                $table->string('plan_type')->nullable();
                $table->string('billing_cycle')->default('monthly');
                $table->string('addon_type')->nullable();
                $table->unsignedInteger('addon_quantity')->default(1);
                $table->unsignedBigInteger('amount');
                $table->unsignedBigInteger('amount_in_cents');
                $table->string('currency', 3)->default('COP');
                $table->string('status')->default('PENDING');
                $table->string('status_message')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->json('raw_payload')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status', 'created_at'], 'idx_billing_tx_tenant_status');
            });
        } else {
            Schema::table('billing_transactions', function (Blueprint $table): void {
                if (!Schema::hasColumn('billing_transactions', 'reference')) {
                    $table->string('reference')->unique();
                }
                if (!Schema::hasColumn('billing_transactions', 'wompi_transaction_id')) {
                    $table->string('wompi_transaction_id')->nullable()->index();
                }
                if (!Schema::hasColumn('billing_transactions', 'purpose')) {
                    $table->string('purpose')->default('subscription');
                }
                if (!Schema::hasColumn('billing_transactions', 'plan_type')) {
                    $table->string('plan_type')->nullable();
                }
                if (!Schema::hasColumn('billing_transactions', 'billing_cycle')) {
                    $table->string('billing_cycle')->default('monthly');
                }
                if (!Schema::hasColumn('billing_transactions', 'addon_type')) {
                    $table->string('addon_type')->nullable();
                }
                if (!Schema::hasColumn('billing_transactions', 'addon_quantity')) {
                    $table->unsignedInteger('addon_quantity')->default(1);
                }
                if (!Schema::hasColumn('billing_transactions', 'amount')) {
                    $table->unsignedBigInteger('amount')->default(0);
                }
                if (!Schema::hasColumn('billing_transactions', 'amount_in_cents')) {
                    $table->unsignedBigInteger('amount_in_cents')->default(0);
                }
                if (!Schema::hasColumn('billing_transactions', 'currency')) {
                    $table->string('currency', 3)->default('COP');
                }
                if (!Schema::hasColumn('billing_transactions', 'status')) {
                    $table->string('status')->default('PENDING');
                }
                if (!Schema::hasColumn('billing_transactions', 'status_message')) {
                    $table->string('status_message')->nullable();
                }
                if (!Schema::hasColumn('billing_transactions', 'applied_at')) {
                    $table->timestamp('applied_at')->nullable();
                }
                if (!Schema::hasColumn('billing_transactions', 'raw_payload')) {
                    $table->json('raw_payload')->nullable();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_transactions');

        Schema::table('tenants', function (Blueprint $table): void {
            $columns = array_filter([
                'wompi_payment_source_id',
                'card_exp_month',
                'card_exp_year',
                'payment_gateway',
            ], fn (string $col): bool => Schema::hasColumn('tenants', $col));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
