<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\PrintTemplateType;
use Database\Factories\PrintTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property PrintTemplateType $type
 * @property array<string, mixed>|null $layout
 * @property array<string, mixed>|null $branding
 * @property bool $is_default
 */
#[Fillable(['team_id', 'name', 'type', 'layout', 'branding', 'is_default'])]
class PrintTemplate extends Model
{
    /** @use HasFactory<PrintTemplateFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PrintTemplateType::class,
            'layout' => 'array',
            'branding' => 'array',
            'is_default' => 'boolean',
        ];
    }
}
