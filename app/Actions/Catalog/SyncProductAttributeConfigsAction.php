<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Models\OrthogonalAttribute;
use App\Models\OrthogonalAttributeOption;
use App\Models\Product;
use App\Models\ProductAttributeConfig;
use App\Models\ProductAttributeOptionConfig;
use Illuminate\Support\Facades\DB;

class SyncProductAttributeConfigsAction
{
    /**
     * Synchronize the configured attributes and enabled options (with optional price adjustments)
     * for a base product, without generating cartesian product_variants.
     *
     * @param  list<array{
     *     attribute_id: int,
     *     sort_order?: int,
     *     is_required?: bool,
     *     options?: list<array{option_id: int, price_adjustment?: int|float|null}>
     * }>  $attributeConfigs
     */
    public function execute(Product $product, array $attributeConfigs): void
    {
        DB::transaction(function () use ($product, $attributeConfigs): void {
            $product->attributeConfigs()->delete();
            $product->optionConfigs()->delete();

            if (empty($attributeConfigs)) {
                return;
            }

            $validAttrIds = OrthogonalAttribute::withoutGlobalScope('tenant')
                ->where('tenant_id', $product->tenant_id)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $validAttrSet = array_flip($validAttrIds);

            $seenAttrIds = [];
            $seenOptionIds = [];

            foreach (array_values($attributeConfigs) as $index => $cfg) {
                $attrId = (int) ($cfg['attribute_id'] ?? $cfg['id'] ?? 0);
                if ($attrId <= 0 || !isset($validAttrSet[$attrId]) || isset($seenAttrIds[$attrId])) {
                    continue;
                }
                $seenAttrIds[$attrId] = true;

                $rawOptions = $cfg['options'] ?? $cfg['enabled_options'] ?? [];
                $validOptionsForAttr = OrthogonalAttributeOption::where('orthogonal_attribute_id', $attrId)
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $validOptionSet = array_flip($validOptionsForAttr);

                $normalizedOptions = [];
                foreach ($rawOptions as $optItem) {
                    if (is_array($optItem)) {
                        $optId = (int) ($optItem['option_id'] ?? $optItem['id'] ?? 0);
                        $priceAdj = (int) round((float) ($optItem['price_adjustment'] ?? 0));
                    } else {
                        $optId = (int) $optItem;
                        $priceAdj = 0;
                    }

                    if ($optId > 0 && isset($validOptionSet[$optId]) && !isset($seenOptionIds[$optId])) {
                        $seenOptionIds[$optId] = true;
                        $normalizedOptions[] = [
                            'option_id' => $optId,
                            'price_adjustment' => $priceAdj,
                        ];
                    }
                }

                // Solo vincular atributos que tengan al menos una opción habilitada
                if (empty($normalizedOptions)) {
                    continue;
                }

                ProductAttributeConfig::create([
                    'product_id' => $product->id,
                    'orthogonal_attribute_id' => $attrId,
                    'sort_order' => isset($cfg['sort_order']) ? (int) $cfg['sort_order'] : $index,
                    'is_required' => array_key_exists('is_required', $cfg) ? (bool) $cfg['is_required'] : true,
                ]);

                foreach ($normalizedOptions as $optData) {
                    ProductAttributeOptionConfig::create([
                        'product_id' => $product->id,
                        'orthogonal_attribute_option_id' => $optData['option_id'],
                        'price_adjustment' => $optData['price_adjustment'],
                    ]);
                }
            }
        });
    }
}
