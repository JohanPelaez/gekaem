<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingTransaction extends Model
{
    use HasFactory;
    use BelongsToTenant;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'reference',
        'wompi_transaction_id',
        'purpose',
        'payment_method_type',
        'plan_type',
        'billing_cycle',
        'addon_type',
        'addon_quantity',
        'amount',
        'amount_in_cents',
        'currency',
        'status',
        'status_message',
        'applied_at',
        'raw_payload',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'addon_quantity' => 'integer',
            'amount' => 'integer',
            'amount_in_cents' => 'integer',
            'applied_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }
}
