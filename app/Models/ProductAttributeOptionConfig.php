<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductAttributeOptionConfig extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'orthogonal_attribute_option_id',
        'price_adjustment',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_adjustment' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, ProductAttributeOptionConfig>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<OrthogonalAttributeOption, ProductAttributeOptionConfig>
     */
    public function option(): BelongsTo
    {
        return $this->belongsTo(OrthogonalAttributeOption::class, 'orthogonal_attribute_option_id');
    }
}
