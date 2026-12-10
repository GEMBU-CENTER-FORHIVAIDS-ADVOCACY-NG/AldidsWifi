<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Database\Factories\PrintPdfJobFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A queued large-batch voucher PDF export. The job renders the
 * selected vouchers in chunks (one part-PDF per chunk) and zips the
 * parts + a code manifest into file_path for download.
 *
 * @property int $id
 * @property int $team_id
 * @property int|null $user_id
 * @property int|null $template_id
 * @property string $selection_label
 * @property array<int, int> $voucher_ids
 * @property int $total
 * @property int $processed
 * @property string $status
 * @property string|null $file_path
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['team_id', 'user_id', 'template_id', 'selection_label', 'voucher_ids', 'total', 'processed', 'status', 'file_path', 'error', 'started_at', 'finished_at'])]
class PrintPdfJob extends Model
{
    /** @use HasFactory<PrintPdfJobFactory> */
    use BelongsToTenant, HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PrintTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(PrintTemplate::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'voucher_ids' => 'array',
            'total' => 'integer',
            'processed' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
