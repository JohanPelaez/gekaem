<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Models\Product;
use App\Models\ProductType;
use Illuminate\Support\Facades\DB;

class DeleteProductTypeAction
{
    /**
     * Delete a product type if no active or trashed products reference it.
     *
     * @return array{deleted: bool, message: string, products_count?: int}
     */
    public function execute(ProductType $productType, int $tenantId): array
    {
        abort_if((int) $productType->tenant_id !== $tenantId, 403);

        $productsCount = Product::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('product_type_id', $productType->id)
            ->count();

        if ($productsCount > 0) {
            return [
                'deleted' => false,
                'products_count' => $productsCount,
                'message' => "No puedes eliminar este tipo porque está asignado a {$productsCount} producto(s). Reasigna esos productos antes de eliminarlo.",
            ];
        }

        DB::transaction(function () use ($productType): void {
            $productType->delete();
        });

        return [
            'deleted' => true,
            'message' => 'Tipo de producto eliminado.',
        ];
    }
}
