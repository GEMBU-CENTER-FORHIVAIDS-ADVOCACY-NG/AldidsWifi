<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property int $sale_id
 * @property PaymentMethod $method
 * @property string $amount
 * @property string $fee
 * @property PaymentStatus $status
 * @property string|null $reference
 * @property string|null $gateway_ref
 * @property string|null $bank_name
 * @property string|null $depositor_name
 * @property string|null $proof_path
 * @property int|null $received_by
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property array<string, mixed>|null $raw
 */
#[Fillable(['team_id', 'sale_id', 'method', 'amount', 'fee', 'status', 'reference', 'gateway_ref', 'bank_name', 'depositor_name', 'proof_path', 'received_by', 'confirmed_by', 'confirmed_at', 'raw'])]
class Payment extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'amount' => 'decimal:2',
            'fee' => 'decimal:2',
            'status' => PaymentStatus::class,
            'confirmed_at' => 'datetime',
            'raw' => 'array',
        ];
    }
}
