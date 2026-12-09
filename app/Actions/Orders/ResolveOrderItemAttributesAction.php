<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Models\OrthogonalAttribute;
use App\Models\OrthogonalAttributeOption;
use App\Models\Product;
use InvalidArgumentException;

class ResolveOrderItemAttributesAction
{
    /**
     * Validate and build an immutable attribute snapshot and readable variant summary
     * for a base product order item.
     *
     * @param  array<int, array<string, mixed>>|null  $selectedAttributesInput
     * @return array{
     *     selected_attributes: ?list<array{
     *         attribute_id: int,
     *         attribute_name: string,
     *         option_id: int,
     *         option_value: string,
     *         price_adjustment: int
     *     }>,
     *     variant_summary: ?string,
     *     price_adjustment_total: int
     * }
     */
    public function execute(Product $product, ?array $selectedAttributesInput): array
    {
        if (empty($selectedAttributesInput)) {
            return [
                'selected_attributes' => null,
                'variant_summary' => null,
                'price_adjustment_total' => 0,
            ];
        }

        $product->loadMissing(['attributeConfigs.attribute', 'optionConfigs.option']);

        $configOrderByAttrId = [];
        foreach ($product->attributeConfigs as $cfg) {
            $configOrderByAttrId[(int) $cfg->orthogonal_attribute_id] = (int) $cfg->sort_order;
        }

        $optionConfigByOptionId = [];
        $enabledOptionIdsByAttrId = [];
        foreach ($product->optionConfigs as $optCfg) {
            $opt = $optCfg->option;
            if ($opt === null) {
                continue;
            }
            $optId = (int) $opt->id;
            $attrId = (int) $opt->orthogonal_attribute_id;
            $optionConfigByOptionId[$optId] = (int) $optCfg->price_adjustment;
            $enabledOptionIdsByAttrId[$attrId][$optId] = true;
        }

        $snapshot = [];
        $seenAttrIds = [];
        $priceAdjustmentTotal = 0;

        foreach ($selectedAttributesInput as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $attrId = (int) ($entry['attribute_id'] ?? 0);
            $optionId = (int) ($entry['option_id'] ?? 0);

            if ($attrId <= 0 || $optionId <= 0 || isset($seenAttrIds[$attrId])) {
                continue;
            }

            /** @var OrthogonalAttributeOption|null $option */
            $option = OrthogonalAttributeOption::with('attribute')->find($optionId);
            if ($option === null || (int) $option->orthogonal_attribute_id !== $attrId) {
                throw new InvalidArgumentException(
                    "La opción seleccionada (#{$optionId}) no corresponde al atributo (#{$attrId}) para el producto '{$product->name}'."
                );
            }

            /** @var OrthogonalAttribute|null $attribute */
            $attribute = $option->attribute;
            if ($attribute === null || (int) $attribute->tenant_id !== (int) $product->tenant_id) {
                throw new InvalidArgumentException(
                    "El atributo seleccionado no pertenece al taller activo."
                );
            }

            // Si el producto tiene opciones configuradas para este atributo, validar que la opción esté habilitada
            if (
                isset($enabledOptionIdsByAttrId[$attrId])
                && !isset($enabledOptionIdsByAttrId[$attrId][$optionId])
            ) {
                throw new InvalidArgumentException(
                    "La opción '{$option->value}' de '{$attribute->name}' no está habilitada para el producto '{$product->name}'."
                );
            }

            $priceAdjustment = array_key_exists($optionId, $optionConfigByOptionId)
                ? $optionConfigByOptionId[$optionId]
                : (int) round((float) ($entry['price_adjustment'] ?? 0));

            $seenAttrIds[$attrId] = true;
            $priceAdjustmentTotal += $priceAdjustment;

            $snapshot[] = [
                'attribute_id' => $attrId,
                'attribute_name' => (string) $attribute->name,
                'option_id' => $optionId,
                'option_value' => (string) $option->value,
                'price_adjustment' => $priceAdjustment,
                '_sort' => $configOrderByAttrId[$attrId] ?? (1000 + $idx),
            ];
        }

        if (empty($snapshot)) {
            return [
                'selected_attributes' => null,
                'variant_summary' => null,
                'price_adjustment_total' => 0,
            ];
        }

        usort($snapshot, fn (array $a, array $b): int => $a['_sort'] <=> $b['_sort']);

        $cleanSnapshot = array_map(static function (array $item): array {
            unset($item['_sort']);

            return $item;
        }, $snapshot);

        $summary = implode(' · ', array_map(
            static fn (array $item): string => "{$item['attribute_name']}: {$item['option_value']}",
            $cleanSnapshot
        ));

        return [
            'selected_attributes' => $cleanSnapshot,
            'variant_summary' => mb_substr($summary, 0, 255),
            'price_adjustment_total' => $priceAdjustmentTotal,
        ];
    }
}
