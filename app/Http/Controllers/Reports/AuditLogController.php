<?php

namespace App\Http\Controllers\Reports;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\PrintTemplate;
use App\Models\Reseller;
use App\Models\Router;
use App\Models\Sale;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tenant audit-trail browser over activity_logs (append-only).
 * Gated by reports.view; CSV export additionally needs reports.export.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsView);

        [$from, $to] = $this->dateRange($request);

        $logs = $this->filteredQuery($team, $request, $from, $to)
            ->with('user')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $labels = $this->subjectLabels($logs->getCollection());

        return Inertia::render('audit-log/index', [
            'logs' => $logs->through(fn (ActivityLog $log) => [
                'id' => $log->id,
                'at' => $log->created_at?->toISOString(),
                'action' => $log->action,
                'user' => $log->user_id ? $log->user->name : 'system',
                'subject' => $labels[$log->id] ?? '—',
                'ip' => $log->ip,
                'meta' => $log->meta,
            ]),
            'filters' => [
                'q' => $request->string('q')->value(),
                'action' => $request->string('action')->value(),
                'user_id' => $request->string('user_id')->value(),
                'from' => $request->string('from')->value(),
                'to' => $request->string('to')->value(),
            ],
            'actions' => ActivityLog::query()
                ->where('team_id', $team->id)
                ->distinct()
                ->orderBy('action')
                ->pluck('action')
                ->values(),
            'users' => $this->loggedUsers($team),
            'canExport' => $request->user()->hasTeamPermission($team, TeamPermission::ReportsExport),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsExport);

        [$from, $to] = $this->dateRange($request);

        $logs = $this->filteredQuery($team, $request, $from, $to)
            ->with('user')
            ->latest('id')
            ->limit(5000)
            ->get();

        $labels = $this->subjectLabels($logs);

        $filename = 'audit-log-'.$team->slug.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($logs, $labels) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['When', 'Action', 'User', 'Subject', 'IP', 'Meta (JSON)']);

            foreach ($logs as $log) {
                fputcsv($out, [
                    $log->created_at?->toDateTimeString(),
                    $log->action,
                    $log->user_id ? $log->user->name : 'system',
                    $labels[$log->id] ?? '—',
                    $log->ip,
                    $log->meta ? json_encode($log->meta) : '',
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function dateRange(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = ! empty($data['from']) ? Carbon::parse((string) $data['from'])->startOfDay() : null;
        $to = ! empty($data['to']) ? Carbon::parse((string) $data['to'])->endOfDay() : null;

        return [$from, $to];
    }

    /**
     * @return Builder<ActivityLog>
     */
    protected function filteredQuery(Team $team, Request $request, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = $request->string('q')->value();
        $action = $request->string('action')->value();
        $userId = $request->string('user_id')->value();

        $query = ActivityLog::query()
            ->where('team_id', $team->id)
            ->when($from, fn ($b) => $b->where('created_at', '>=', $from))
            ->when($to, fn ($b) => $b->where('created_at', '<=', $to))
            ->when($action !== '', fn ($b) => $b->where('action', $action))
            ->when($userId !== '' && ctype_digit($userId), fn ($b) => $b->where('user_id', (int) $userId))
            ->when($q !== '', function ($b) use ($q) {
                $b->where(function ($sub) use ($q) {
                    $sub->where('action', 'like', '%'.$q.'%')
                        ->orWhere('subject_type', 'like', '%'.$q.'%')
                        ->when(ctype_digit($q), fn ($s) => $s->orWhere('subject_id', (int) $q))
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%'.$q.'%'));
                });
            });

        return $query;
    }

    /**
     * Human labels for subjects (Sale receipt, voucher code, router
     * host, …), preloaded per type for the page.
     *
     * @param  Collection<int, ActivityLog>  $logs
     * @return array<int, string> activity_log_id => label
     */
    protected function subjectLabels($logs): array
    {
        $labels = [];
        $byType = [];

        foreach ($logs as $log) {
            if ($log->subject_type && $log->subject_id) {
                $byType[$log->subject_type][] = $log;
            }
        }

        foreach ($byType as $type => $typeLogs) {
            $ids = array_map(fn ($l) => (int) $l->subject_id, $typeLogs);
            $map = $this->labelMap($type, $ids);

            foreach ($typeLogs as $log) {
                $base = class_basename($type).'#'.$log->subject_id;
                $labels[$log->id] = $map[(int) $log->subject_id] ?? $base;
            }
        }

        return $labels;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    protected function labelMap(string $type, array $ids): array
    {
        $result = match ($type) {
            Sale::class => Sale::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Sale $m) => [$m->id => 'Sale '.($m->receipt_no ?? '#'.$m->id)]),
            Voucher::class => Voucher::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Voucher $m) => [$m->id => 'Voucher '.$m->code]),
            Router::class => Router::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Router $m) => [$m->id => 'Router '.($m->identity ?? $m->host)]),
            Plan::class => Plan::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Plan $m) => [$m->id => 'Plan '.$m->name]),
            Customer::class => Customer::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Customer $m) => [$m->id => 'Customer '.($m->name ?? $m->phone ?? '#'.$m->id)]),
            Reseller::class => Reseller::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Reseller $m) => [$m->id => 'Reseller '.$m->name]),
            PrintTemplate::class => PrintTemplate::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (PrintTemplate $m) => [$m->id => 'Template '.$m->name]),
            Team::class => Team::query()->whereIn('id', $ids)->get()
                ->mapWithKeys(fn (Team $m) => [$m->id => 'Team '.$m->name]),
            default => collect(),
        };

        return $result->all();
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    protected function loggedUsers(Team $team): array
    {
        $ids = ActivityLog::query()
            ->where('team_id', $team->id)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        if ($ids->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->values()
            ->all();
    }
}
