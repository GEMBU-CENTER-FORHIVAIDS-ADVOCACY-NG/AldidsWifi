<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $team_id
 * @property string|null $name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $notes
 * @property bool $blacklisted
 * @property string|null $blacklist_reason
 * @property int $purchases_count
 * @property string|null $spent
 * @property-read Collection<int, Sale> $sales
 */
#[Fillable(['team_id', 'name', 'phone', 'email', 'notes', 'blacklisted', 'blacklist_reason'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToTenant, HasFactory;

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['blacklisted' => 'boolean'];
    }
}
