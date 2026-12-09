<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Models\ProductType;
use Illuminate\Support\Facades\DB;

class UpdateProductTypeAction
{
    /**
     * Update a product type name and return it with its products count.
     */
    public function execute(ProductType $productType, int $tenantId, string $name): ProductType
    {
        abort_if((int) $productType->tenant_id !== $tenantId, 403);

        DB::transaction(function () use ($productType, $name): void {
            $productType->update([
                'name' => trim($name),
            ]);
        });

        /** @var ProductType $fresh */
        $fresh = $productType->fresh();

        return $fresh->loadCount([
            'products' => fn ($query) => $query->withTrashed(),
        ]);
    }
}
