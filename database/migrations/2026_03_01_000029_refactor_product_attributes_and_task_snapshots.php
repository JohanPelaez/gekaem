<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_attribute_configs')) {
            Schema::create('product_attribute_configs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->unsignedBigInteger('orthogonal_attribute_id');
                $table->foreign('orthogonal_attribute_id', 'fk_pac_attribute')
                    ->references('id')
                    ->on('orthogonal_attributes')
                    ->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_required')->default(true);
                $table->timestamps();

                $table->unique(['product_id', 'orthogonal_attribute_id'], 'uniq_prod_attr_cfg');
            });
        }

        if (!Schema::hasTable('product_attribute_option_configs')) {
            Schema::create('product_attribute_option_configs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->unsignedBigInteger('orthogonal_attribute_option_id');
                $table->foreign('orthogonal_attribute_option_id', 'fk_paoc_option')
                    ->references('id')
                    ->on('orthogonal_attribute_options')
                    ->cascadeOnDelete();
                $table->integer('price_adjustment')->default(0);
                $table->timestamps();

                $table->unique(['product_id', 'orthogonal_attribute_option_id'], 'uniq_prod_attr_opt_cfg');
            });
        }

        if (Schema::hasTable('production_tasks')) {
            Schema::table('production_tasks', function (Blueprint $table): void {
                if (!Schema::hasColumn('production_tasks', 'product_id')) {
                    $table->foreignId('product_id')
                        ->nullable()
                        ->after('order_id')
                        ->constrained('products')
                        ->nullOnDelete();
                }

                if (!Schema::hasColumn('production_tasks', 'selected_attributes')) {
                    $table->json('selected_attributes')->nullable()->after('item_name_snapshot');
                }

                if (!Schema::hasColumn('production_tasks', 'variant_summary')) {
                    $table->string('variant_summary', 255)->nullable()->after('selected_attributes');
                }
            });

            // Permitir product_variant_id nulo para nuevas tareas Just-in-Time sin variantes cartesianas
            Schema::table('production_tasks', function (Blueprint $table): void {
                $table->unsignedBigInteger('product_variant_id')->nullable()->change();
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table): void {
                if (!Schema::hasColumn('order_items', 'selected_attributes')) {
                    $table->json('selected_attributes')->nullable();
                }

                if (!Schema::hasColumn('order_items', 'variant_summary')) {
                    $table->string('variant_summary', 255)->nullable();
                }
            });
        }

        $this->backfillExistingProductAttributes();
        $this->backfillExistingProductionTasks();
    }

    /**
     * Populate product_attribute_configs and product_attribute_option_configs
     * from existing pre-generated product_variants without data loss.
     */
    private function backfillExistingProductAttributes(): void
    {
        if (
            !Schema::hasTable('product_variants')
            || !Schema::hasTable('product_variant_options')
            || !Schema::hasTable('orthogonal_attribute_options')
        ) {
            return;
        }

        $rows = DB::table('product_variants as pv')
            ->join('product_variant_options as pvo', 'pvo.product_variant_id', '=', 'pv.id')
            ->join('orthogonal_attribute_options as oao', 'oao.id', '=', 'pvo.orthogonal_attribute_option_id')
            ->select(
                'pv.product_id',
                'oao.orthogonal_attribute_id',
                'oao.id as option_id'
            )
            ->distinct()
            ->orderBy('pv.product_id')
            ->orderBy('oao.orthogonal_attribute_id')
            ->orderBy('oao.id')
            ->get();

        $now = now();
        $attrOrderByProduct = [];

        foreach ($rows as $row) {
            $productId = (int) $row->product_id;
            $attrId = (int) $row->orthogonal_attribute_id;
            $optionId = (int) $row->option_id;

            if (!isset($attrOrderByProduct[$productId])) {
                $attrOrderByProduct[$productId] = [];
            }

            if (!array_key_exists($attrId, $attrOrderByProduct[$productId])) {
                $sortOrder = count($attrOrderByProduct[$productId]);
                $attrOrderByProduct[$productId][$attrId] = $sortOrder;

                DB::table('product_attribute_configs')->insertOrIgnore([
                    'product_id' => $productId,
                    'orthogonal_attribute_id' => $attrId,
                    'sort_order' => $sortOrder,
                    'is_required' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('product_attribute_option_configs')->insertOrIgnore([
                'product_id' => $productId,
                'orthogonal_attribute_option_id' => $optionId,
                'price_adjustment' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Backfill product_id, selected_attributes and variant_summary on legacy production_tasks
     * so historical orders keep their exact variant labels.
     */
    private function backfillExistingProductionTasks(): void
    {
        if (!Schema::hasTable('production_tasks') || !Schema::hasTable('product_variants')) {
            return;
        }

        $tasks = DB::table('production_tasks as pt')
            ->join('product_variants as pv', 'pv.id', '=', 'pt.product_variant_id')
            ->where(function ($q): void {
                $q->whereNull('pt.product_id')
                    ->orWhereNull('pt.variant_summary');
            })
            ->select(
                'pt.id as task_id',
                'pt.product_id as current_product_id',
                'pt.product_variant_id',
                'pt.variant_summary as current_summary',
                'pt.selected_attributes as current_selected',
                'pv.product_id as variant_product_id',
                'pv.name_label as variant_name_label'
            )
            ->get();

        foreach ($tasks as $task) {
            $update = [];

            if ($task->current_product_id === null && $task->variant_product_id !== null) {
                $update['product_id'] = (int) $task->variant_product_id;
            }

            if ($task->current_summary === null) {
                $options = DB::table('product_variant_options as pvo')
                    ->join('orthogonal_attribute_options as oao', 'oao.id', '=', 'pvo.orthogonal_attribute_option_id')
                    ->join('orthogonal_attributes as oa', 'oa.id', '=', 'oao.orthogonal_attribute_id')
                    ->where('pvo.product_variant_id', $task->product_variant_id)
                    ->orderBy('oa.name')
                    ->orderBy('oao.id')
                    ->select(
                        'oa.id as attribute_id',
                        'oa.name as attribute_name',
                        'oao.id as option_id',
                        'oao.value as option_value'
                    )
                    ->get();

                if ($options->isNotEmpty()) {
                    $snapshot = $options->map(fn ($o): array => [
                        'attribute_id' => (int) $o->attribute_id,
                        'attribute_name' => (string) $o->attribute_name,
                        'option_id' => (int) $o->option_id,
                        'option_value' => (string) $o->option_value,
                        'price_adjustment' => 0,
                    ])->values()->all();

                    $summary = $options
                        ->map(fn ($o): string => "{$o->attribute_name}: {$o->option_value}")
                        ->implode(' · ');

                    $update['variant_summary'] = mb_substr($summary, 0, 255);
                    if ($task->current_selected === null) {
                        $update['selected_attributes'] = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
                    }
                } else {
                    $label = trim((string) ($task->variant_name_label ?? ''));
                    if ($label !== '' && mb_strtolower($label) !== 'estándar' && mb_strtolower($label) !== 'estandar') {
                        $update['variant_summary'] = mb_substr($label, 0, 255);
                    }
                }
            }

            if (!empty($update)) {
                DB::table('production_tasks')
                    ->where('id', $task->task_id)
                    ->update($update);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('production_tasks')) {
            Schema::table('production_tasks', function (Blueprint $table): void {
                if (Schema::hasColumn('production_tasks', 'variant_summary')) {
                    $table->dropColumn('variant_summary');
                }
                if (Schema::hasColumn('production_tasks', 'selected_attributes')) {
                    $table->dropColumn('selected_attributes');
                }
                if (Schema::hasColumn('production_tasks', 'product_id')) {
                    $table->dropConstrainedForeignId('product_id');
                }
            });
        }

        Schema::dropIfExists('product_attribute_option_configs');
        Schema::dropIfExists('product_attribute_configs');
    }
};
