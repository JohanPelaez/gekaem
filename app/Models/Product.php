<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'product_type_id',
        'workflow_id',
        'name',
        'barcode',
        'barcode_format',
        'base_production_minutes',
        'production_time_unit',
        'buffer_percentage',
        'base_price',
        'is_active',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'formatted_time',
        'configured_attributes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_production_minutes' => 'integer',
            'buffer_percentage' => 'integer',
            'base_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the human formatted production time.
     */
    protected function formattedTime(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn (): string => \App\Support\ProductionTimeConverter::formatHuman(
                (int) $this->base_production_minutes,
                $this->tenant?->daily_productive_minutes ?? 480
            )
        );
    }

    /**
     * Get the product type for this product.
     *
     * @return BelongsTo<ProductType, Product>
     */
    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    /**
     * Get the workflow linked to this product.
     *
     * @return BelongsTo<Workflow, Product>
     */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class)->withTrashed();
    }

    /**
     * Get the configured attributes with their enabled options and price adjustments.
     *
     * @return \Illuminate\Database\Eloquent\Casts\Attribute<list<array<string, mixed>>, never>
     */
    protected function configuredAttributes(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function (): array {
                if (!$this->relationLoaded('attributeConfigs')) {
                    return [];
                }

                $optionConfigs = $this->relationLoaded('optionConfigs')
                    ? $this->optionConfigs
                    : collect();

                $optionsByAttrId = [];
                foreach ($optionConfigs as $optCfg) {
                    $option = $optCfg->option;
                    if ($option === null) {
                        continue;
                    }
                    $attrId = (int) $option->orthogonal_attribute_id;
                    $optionsByAttrId[$attrId][] = [
                        'id' => (int) $option->id,
                        'value' => (string) $option->value,
                        'sku_suffix' => $option->sku_suffix,
                        'price_adjustment' => (int) $optCfg->price_adjustment,
                    ];
                }

                $result = [];
                foreach ($this->attributeConfigs->sortBy('sort_order') as $cfg) {
                    $attr = $cfg->attribute;
                    if ($attr === null) {
                        continue;
                    }
                    $attrId = (int) $attr->id;
                    $result[] = [
                        'id' => $attrId,
                        'name' => (string) $attr->name,
                        'sort_order' => (int) $cfg->sort_order,
                        'is_required' => (bool) $cfg->is_required,
                        'enabled_options' => $optionsByAttrId[$attrId] ?? [],
                    ];
                }

                return $result;
            }
        );
    }

    /**
     * Get the product attribute configurations for this product.
     *
     * @return HasMany<ProductAttributeConfig>
     */
    public function attributeConfigs(): HasMany
    {
        return $this->hasMany(ProductAttributeConfig::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Get the product attribute option configurations for this product.
     *
     * @return HasMany<ProductAttributeOptionConfig>
     */
    public function optionConfigs(): HasMany
    {
        return $this->hasMany(ProductAttributeOptionConfig::class)->orderBy('id');
    }

    /**
     * Get the variants defined for this product.
     *
     * @return HasMany<ProductVariant>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Get the bill of materials (BOM) requirements for this product.
     *
     * @return HasMany<ProductMaterialRequirement>
     */
    public function materialRequirements(): HasMany
    {
        return $this->hasMany(ProductMaterialRequirement::class);
    }

    /**
     * Alias for materialRequirements to support both conventions.
     *
     * @return HasMany<ProductMaterialRequirement>
     */
    public function materials(): HasMany
    {
        return $this->materialRequirements();
    }
}
