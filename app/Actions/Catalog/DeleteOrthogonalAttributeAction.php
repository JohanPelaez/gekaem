<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Models\OrthogonalAttribute;
use Illuminate\Support\Facades\DB;

class DeleteOrthogonalAttributeAction
{
    /**
     * Delete an orthogonal attribute and its orphan options if not referenced by any product variant.
     *
     * @return array{deleted: bool, message: string, usage_count?: int}
     */
    public function execute(OrthogonalAttribute $attribute, int $tenantId): array
    {
        abort_if((int) $attribute->tenant_id !== $tenantId, 403);

        $configProdIds = DB::table('product_attribute_configs')
            ->where('orthogonal_attribute_id', $attribute->id)
            ->pluck('product_id');

        $legacyProdIds = DB::table('product_variant_options as pvo')
            ->join('orthogonal_attribute_options as oao', 'oao.id', '=', 'pvo.orthogonal_attribute_option_id')
            ->join('product_variants as pv', 'pv.id', '=', 'pvo.product_variant_id')
            ->where('oao.orthogonal_attribute_id', $attribute->id)
            ->pluck('pv.product_id');

        $usageCount = $configProdIds->concat($legacyProdIds)->unique()->count();

        if ($usageCount > 0) {
            return [
                'deleted' => false,
                'usage_count' => $usageCount,
                'message' => "No puedes eliminar este atributo porque está en uso en {$usageCount} producto(s).",
            ];
        }

        DB::transaction(function () use ($attribute): void {
            $attribute->options()->delete();
            $attribute->delete();
        });

        return [
            'deleted' => true,
            'message' => 'Atributo eliminado correctamente.',
        ];
    }
}
