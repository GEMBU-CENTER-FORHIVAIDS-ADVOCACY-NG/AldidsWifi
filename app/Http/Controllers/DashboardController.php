<?php

namespace App\Http\Controllers;

use App\Enums\RouterStatus;
use App\Enums\VoucherStatus;
use App\Models\CashShift;
use App\Models\ConfigComponent;
use App\Models\HourlyActiveSession;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Reseller;
use App\Models\Router;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\TenantSetting;
use App\Models\Voucher;
use App\Services\SalesReportService;
use App\Services\VoucherService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SalesReportService $reports, VoucherService $vouchers): Response|RedirectResponse
    {
        $email = strtolower($request->user()->email);
        $team = $this->routeTeam($request);

        $pendingInvitations = TeamInvitation::query()
            ->with(['inviter', 'team'])
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->latest()
            ->get()
            ->map(fn (TeamInvitation $invitation) => [
                'code' => $invitation->code,
                'inviterName' => $invitation->inviter->name,
                'team' => [
                    'name' => $invitation->team->name,
                    'slug' => $invitation->team->slug,
                ],
            ]);

        // Resellers land on their own wallet portal, not the tenant dashboard.
        if (Reseller::query()->where('team_id', $team->id)->where('user_id', $request->user()->id)->exists()) {
            return redirect()->route('reseller.portal');
        }

        $router = Router::query()->where('team_id', $team->id)->first();

        $driftComponents = ConfigComponent::query()
            ->where('team_id', $team->id)
            ->where('status', '!=', 'ok')
            ->get(['key', 'status', 'last_checked_at']);

        $inventory = $vouchers->inventoryCounts();
        $monthFrom = now()->subDays(29);
        $prevFrom = now()->subDays(59);
        $prevTo = now()->subDays(30);
        $monthSummary = $reports->summary($team, $monthFrom, now());
        $prevSummary = $reports->summary($team, $prevFrom, $prevTo);
        $prevGross = (float) $prevSummary['gross'];
        $monthGross = (float) $monthSummary['gross'];

        return Inertia::render('dashboard', [
            'pendingInvitations' => $pendingInvitations,
            'stats' => [
                'today' => $reports->summary($team, now(), now()),
                'byMethod' => $reports->byMethod($team, now(), now()),
                'month' => $monthSummary,
                'monthChangePct' => $prevGross > 0
                    ? round((($monthGross - $prevGross) / $prevGross) * 100, 1)
                    : null,
                'byMethod30' => $reports->byMethod($team, $monthFrom, now()),
                'byChannel30' => $reports->byChannel($team, $monthFrom, now()),
                'byPlan30' => array_slice($reports->byPlan($team, $monthFrom, now()), 0, 6),
                'trend14' => $reports->dailyTotals($team, now()->subDays(13), now()),
                'peakHours' => $this->peakHours($team),
                'sessionTrend' => $this->sessionTrend($team),
                'voucherInventory' => $inventory,
                'lowStock' => $inventory[VoucherStatus::Unused->value] < 10,
                'activeUsers' => (int) (TenantSetting::getValue($team->id, 'last_active_sessions', '0') ?? 0),
                'lastSyncAt' => TenantSetting::getValue($team->id, 'last_session_sync_at'),
                'alerts' => $this->alerts($team, $router),
                'drift' => [
                    'problems' => $driftComponents->count(),
                    'components' => $driftComponents->pluck('key')->values(),
                    'checkedAt' => ConfigComponent::query()->where('team_id', $team->id)->max('last_checked_at'),
                ],
                'voucherUnused' => Voucher::query()->where('team_id', $team->id)->where('status', VoucherStatus::Unused->value)->count(),
                'voucherActive' => Voucher::query()->where('team_id', $team->id)->where('status', VoucherStatus::Active->value)->count(),
                'pendingTransfers' => Payment::query()->where('team_id', $team->id)->where('status', 'pending_confirmation')->count(),
                'router' => $router ? [
                    'status' => $router->status->value,
                    'identity' => $router->identity,
                    'version' => $router->version,
                    'lastSeenAt' => $router->last_seen_at?->toISOString(),
                ] : null,
                'openShift' => CashShift::query()
                    ->where('team_id', $team->id)
                    ->where('cashier_id', $request->user()->id)
                    ->whereNull('closed_at')
                    ->exists(),
                'currency' => $team->currency,
                'suspended' => $team->isSuspended(),
            ],
        ]);
    }

    /**
     * Peak simultaneous sessions by hour of day over the last 7 days
     * (recorded by session sync in hourly_active_sessions).
     *
     * @return array<int, array{hour: int, label: string, peak: int}>
     */
    protected function peakHours(Team $team): array
    {
        $rows = HourlyActiveSession::query()
            ->where('team_id', $team->id)
            ->where('hour', '>=', now()->subDays(7))
            ->get(['hour', 'active_count']);

        $byHour = array_fill(0, 24, 0);
        foreach ($rows as $row) {
            $h = (int) $row->hour->format('G');
            $byHour[$h] = max($byHour[$h], (int) $row->active_count);
        }

        return collect(range(0, 23))->map(fn ($h) => [
            'hour' => $h,
            'label' => sprintf('%02d:00', $h),
            'peak' => $byHour[$h],
        ])->values()->all();
    }

    /**
     * Hourly peak-session counts for the last 24 hours (concurrency
     * over time), zero-filled for missing buckets.
     *
     * @return array<int, array{label: string, peak: int}>
     */
    protected function sessionTrend(Team $team): array
    {
        $rows = HourlyActiveSession::query()
            ->where('team_id', $team->id)
            ->where('hour', '>=', now()->subHours(24)->startOfHour())
            ->get(['hour', 'active_count']);

        $byHour = [];
        foreach ($rows as $row) {
            $key = $row->hour->format('Y-m-d H:00');
            $byHour[$key] = max($byHour[$key] ?? 0, (int) $row->active_count);
        }

        $series = [];
        $cursor = now()->subHours(23)->startOfHour();

        for ($i = 0; $i < 24; $i++) {
            $key = $cursor->format('Y-m-d H:00');
            $series[] = [
                'label' => $cursor->format('H:00'),
                'peak' => $byHour[$key] ?? 0,
            ];
            $cursor = $cursor->addHour();
        }

        return $series;
    }

    /**
     * @return array<int, array{type: string, message: string}>
     */
    protected function alerts(Team $team, ?Router $router): array
    {
        $alerts = [];

        if (! $router) {
            $alerts[] = ['type' => 'router_missing', 'message' => 'No MikroTik router connected yet — add one on the Router page.'];
        } elseif ($router->status !== RouterStatus::Online) {
            $alerts[] = ['type' => 'router_offline', 'message' => 'MikroTik router is '.$router->status->value.' (last seen '.($router->last_seen_at?->diffForHumans() ?? 'never').').'];
        }

        foreach (PaymentGateway::query()->where('team_id', $team->id)->where('enabled', true)->pluck('provider') as $provider) {
            if (! $this->gatewayReachable($provider->value)) {
                $alerts[] = ['type' => 'gateway_unreachable', 'message' => ucfirst($provider->value).' API is not reachable from this server.'];
            }
        }

        $unprovisioned = Voucher::query()
            ->where('team_id', $team->id)
            ->where('source', '!=', 'userman')
            ->whereNull('router_user_id')
            ->whereIn('status', ['sold', 'active'])
            ->where('sold_at', '<', now()->subMinutes(15))
            ->count();

        if ($unprovisioned > 0) {
            $alerts[] = ['type' => 'provisioning_failed', 'message' => $unprovisioned.' sold voucher(s) are still awaiting router provisioning.'];
        }

        return $alerts;
    }

    protected function gatewayReachable(string $provider): bool
    {
        return Cache::remember('gateway-reach-'.$provider, 60, function () use ($provider) {
            $url = $provider === 'flutterwave' ? 'https://api.flutterwave.com/v3/' : 'https://api.paystack.co/';
            try {
                Http::timeout(5)->acceptJson()->get($url);

                return true;
            } catch (\Throwable) {
                return false;
            }
        });
    }
}
