<?php

namespace App\Support;

use App\Models\Team;
use Illuminate\Support\Facades\DB;

class ReceiptNumberService
{
    /**
     * Next sequential receipt number for the tenant. Must be called
     * inside a transaction so a rolled-back sale does not burn a
     * number ("no gaps on success").
     */
    public function next(Team $team): string
    {
        return DB::transaction(function () use ($team) {
            $locked = Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $locked->increment('receipt_counter');

            return 'R-'.str_pad((string) $locked->fresh()->receipt_counter, 6, '0', STR_PAD_LEFT);
        }, 3);
    }
}
