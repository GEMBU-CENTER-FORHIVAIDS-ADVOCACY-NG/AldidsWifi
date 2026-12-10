<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Request;

class ActivityLogger
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function log(string $action, ?Team $team = null, ?User $user = null, ?Model $subject = null, array $meta = []): ActivityLog
    {
        $user ??= Request::user();
        $team ??= app(TenantContext::class)->team();

        return ActivityLog::create([
            'team_id' => $team?->id,
            'user_id' => $user?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'meta' => $meta ?: null,
            'ip' => Request::ip(),
        ]);
    }
}
