<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Models\OrthogonalAttribute;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class UpdateOrthogonalAttributeAction
{
    /**
     * Update an orthogonal attribute and synchronize its options without breaking existing variants.
     *
     * @param  array<int, array{id?: int|null, value: string, sku_suffix?: string|null}>|null  $options
     * @return array{success: bool, message: string, attribute?: OrthogonalAttribute}
     */
    public function execute(OrthogonalAttribute $attribute, int $tenantId, string $name, ?array $options = null): array
    {
        abort_if((int) $attribute->tenant_id !== $tenantId, 403);

        try {
            DB::transaction(function () use ($attribute, $name, $options): void {
                $attribute->update([
                    'name' => trim($name),
                ]);

                if ($options === null) {
                    return;
                }

                $existingOptions = $attribute->options()->get()->keyBy('id');
                $keptIds = [];

                foreach ($options as $optData) {
                    if (!empty($optData['id']) && $existingOptions->has((int) $optData['id'])) {
                        $keptIds[] = (int) $optData['id'];
                    }
                }

                // Verificar que ninguna opción removida esté en uso en productos o variantes existentes
                foreach ($existingOptions as $existingId => $existingOption) {
                    if (!in_array((int) $existingId, $keptIds, true)) {
                        $usedInConfigs = DB::table('product_attribute_option_configs')
                            ->where('orthogonal_attribute_option_id', (int) $existingId)
                            ->exists();
                        if ($usedInConfigs || $existingOption->variants()->exists()) {
                            throw new RuntimeException(
                                "No puedes quitar la opción \"{$existingOption->value}\" porque está en uso en productos o variantes existentes."
                            );
                        }
                    }
                }

                // Eliminar únicamente las opciones removidas que no están en uso
                foreach ($existingOptions as $existingId => $existingOption) {
                    if (!in_array((int) $existingId, $keptIds, true)) {
                        $existingOption->delete();
                    }
                }

                // Actualizar opciones existentes (conservando IDs) y crear nuevas
                foreach ($options as $optData) {
                    $val = trim((string) ($optData['value'] ?? ''));
                    if ($val === '') {
                        continue;
                    }

                    $cleaned = preg_replace('/[^a-zA-Z0-9]/', '', $val) ?? '';
                    $defaultSuffix = strtoupper(substr($cleaned !== '' ? $cleaned : 'OPT', 0, 4));
                    $rawSuffix = isset($optData['sku_suffix']) ? trim((string) $optData['sku_suffix']) : '';
                    $suffix = $rawSuffix !== '' ? strtoupper($rawSuffix) : $defaultSuffix;

                    if (!empty($optData['id']) && $existingOptions->has((int) $optData['id'])) {
                        $existingOptions->get((int) $optData['id'])->update([
                            'value' => $val,
                            'sku_suffix' => $suffix,
                        ]);
                    } else {
                        $attribute->options()->create([
                            'value' => $val,
                            'sku_suffix' => $suffix,
                        ]);
                    }
                }
            });
        } catch (RuntimeException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        /** @var OrthogonalAttribute $fresh */
        $fresh = $attribute->fresh()->load([
            'options' => fn ($query) => $query->withCount('variants')->orderBy('id'),
        ]);

        $configProdIds = DB::table('product_attribute_configs')
            ->where('orthogonal_attribute_id', $fresh->id)
            ->pluck('product_id');

        $legacyProdIds = DB::table('product_variant_options as pvo')
            ->join('orthogonal_attribute_options as oao', 'oao.id', '=', 'pvo.orthogonal_attribute_option_id')
            ->join('product_variants as pv', 'pv.id', '=', 'pvo.product_variant_id')
            ->where('oao.orthogonal_attribute_id', $fresh->id)
            ->pluck('pv.product_id');

        $usageCount = $configProdIds->concat($legacyProdIds)->unique()->count();

        $fresh->setAttribute('usage_count', $usageCount);
        $fresh->setAttribute('products_count', $usageCount);

        return [
            'success' => true,
            'message' => 'Atributo actualizado correctamente.',
            'attribute' => $fresh,
        ];
    }
}
