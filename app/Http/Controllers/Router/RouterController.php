<?php

namespace App\Http\Controllers\Router;

use App\Enums\RouterStatus;
use App\Enums\TeamPermission;
use App\Enums\VoucherStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ProvisionVoucherOnRouter;
use App\Models\ConfigComponent;
use App\Models\ConfigRun;
use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\RouterSnapshot;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Services\BootstrapSnippetService;
use App\Services\HotspotFallbackPagesService;
use App\Services\HotspotLoginPageService;
use App\Services\RouterConfigApplier;
use App\Services\RouterDriverDetector;
use App\Services\RouterImportService;
use App\Services\RouterScanner;
use App\Services\RouterSessionSyncService;
use App\Support\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RouterController extends Controller
{
    public function index(Request $request, RouterClientFactory $factory): Response
    {
        $team = $this->routeTeam($request);
        $router = Router::query()->where('team_id', $team->id)->first();

        $components = $router
            ? ConfigComponent::query()->where('router_id', $router->id)->orderBy('key')->get()
                ->map(fn (ConfigComponent $component) => [
                    'key' => $component->key,
                    'status' => $component->status->value,
                    'lastCheckedAt' => $component->last_checked_at?->toISOString(),
                    'lastError' => $component->last_error,
                ])->values()
            : [];

        $canManage = $request->user()->hasTeamPermission($team, TeamPermission::RouterManage);

        return Inertia::render('router/index', [
            'router' => $router ? [
                'id' => $router->id,
                'name' => $router->name,
                'host' => $router->host,
                'port' => $router->port,
                'driver' => $router->driver->value,
                'username' => $router->username,
                'useSsl' => $router->use_ssl,
                'hotspotDnsName' => $router->hotspot_dns_name,
                'status' => $router->status->value,
                'version' => $router->version,
                'identity' => $router->identity,
                'lastSeenAt' => $router->last_seen_at?->toISOString(),
                'disconnectedAt' => $router->disconnected_at?->toISOString(),
                // Password is never sent to the frontend.
                'hasPassword' => true,
            ] : null,
            'components' => $components,
            'canManage' => $canManage,
            'canApply' => $request->user()->hasTeamPermission($team, TeamPermission::RouterApply),
            'userManager' => $router ? $this->userManagerDetails($router, $factory) : null,
            'snapshots' => $router
                ? $router->snapshots()->latest('id')->limit(10)->get()->map(fn ($s) => [
                    'id' => $s->id,
                    'type' => $s->type,
                    'takenAt' => $s->taken_at?->toISOString(),
                    'createdAt' => $s->created_at?->toISOString(),
                    'canRollback' => $s->type === 'state',
                ])->values()
                : [],
            'supportedComponents' => RouterConfigApplier::supportedComponents(),
            'metrics' => $router ? $this->metricsSeries($router) : [],
            // Live session rows (usernames/IPs/MACs) are manager-only.
            'activeSessions' => $router && $canManage && $router->status === RouterStatus::Online
                ? $this->activeSessions($router, $factory)
                : [],
            'routerSettings' => $team->setting('router', []),
        ]);
    }

    public function store(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'driver' => ['nullable', 'in:rest,binary_api,fake'],
            'username' => ['required', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'min:1', 'max:255'],
            'use_ssl' => ['nullable', 'boolean'],
            'hotspot_dns_name' => ['nullable', 'string', 'max:255'],
        ]);

        $existing = Router::query()->where('team_id', $team->id)->first();
        abort_if(! $existing && empty($data['password']), 422, 'A password is required for a new router.');

        $attributes = [
            'name' => $data['name'] ?? null,
            'host' => $data['host'],
            'port' => $data['port'] ?? 443,
            'driver' => $data['driver'] ?? 'rest',
            'username' => $data['username'],
            'use_ssl' => $data['use_ssl'] ?? true,
            'hotspot_dns_name' => $data['hotspot_dns_name'] ?? null,
        ];

        // Blank password on update keeps the stored (encrypted) one.
        if (! empty($data['password'])) {
            $attributes['password'] = $data['password'];
        }

        $router = Router::updateOrCreate(['team_id' => $team->id], $attributes);

        $activity->log('router.saved', $team, $request->user(), $router);

        return $this->success('Router saved. Run a connection test / scan.');
    }

    public function testConnection(Request $request, RouterClientFactory $factory, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $router = $this->routerFor($team);
        $result = $this->attemptConnection($router, $team, $request->user(), $activity);

        if (! $result['ok']) {
            return $this->failure('Connection failed (REST and binary API both failed): '.$result['error']);
        }

        return $this->success($result['message']);
    }

    /**
     * Pause this router: credentials/history are kept, but health
     * checks, session sync, drift scans and provisioning stop until
     * reconnected. Nothing is written to the MikroTik itself.
     */
    public function disconnect(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        if ($router->isDisconnected()) {
            return $this->failure('Router is already disconnected.');
        }

        $router->update([
            'disconnected_at' => now(),
            'status' => RouterStatus::Offline,
        ]);

        $activity->log('router.disconnected', $team, $request->user(), $router, [
            'host' => $router->host,
        ]);

        return $this->success('Router disconnected. The MikroTik configuration is untouched; health checks, session sync and provisioning are paused until you reconnect.');
    }

    public function reconnect(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        if (! $router->isDisconnected()) {
            return $this->failure('Router is not disconnected.');
        }

        $router->update(['disconnected_at' => null]);

        $activity->log('router.reconnected', $team, $request->user(), $router, [
            'host' => $router->host,
        ]);

        $result = $this->attemptConnection($router, $team, $request->user(), $activity);

        if (! $result['ok']) {
            return $this->failure('Router reconnected (pause cleared) but the connection test failed: '.$result['error']);
        }

        // Catch-up: provision vouchers sold while disconnected that
        // never reached the router (queued with retry).
        $pending = Voucher::query()
            ->where('team_id', $team->id)
            ->where('status', VoucherStatus::Sold->value)
            ->whereNull('router_user_id')
            ->latest('id')
            ->limit(200)
            ->pluck('id');

        foreach ($pending as $voucherId) {
            ProvisionVoucherOnRouter::dispatch($team->id, $voucherId, 'provision');
        }

        $note = $pending->isNotEmpty()
            ? ' Provisioning '.$pending->count().' voucher(s) sold while disconnected.'
            : '';

        return $this->success('Router reconnected. '.$result['message'].$note);
    }

    /**
     * Remove the router AND wipe all of this tenant's records
     * (plans, vouchers, sales, customers, payments, shifts, print
     * data, resellers, summaries, settings rows, invitations and
     * the audit trail), leaving an empty tenant ready to set up
     * again. The MikroTik configuration itself is NOT changed —
     * existing hotspot users keep working on the device. Other
     * tenants are never touched. The removal itself is logged
     * after the wipe so one audit entry survives.
     */
    public function remove(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        $meta = [
            'host' => $router->host,
            'driver' => $router->driver->value,
            'identity' => $router->identity,
        ];

        $deleted = DB::transaction(function () use ($team, $router) {
            $tables = [
                'sale_items',
                'payments',
                'sales',
                'reseller_transactions',
                'print_pdf_jobs',
                'print_jobs',
                'resellers',
                'cash_movements',
                'cash_shifts',
                'vouchers',
                'voucher_batches',
                'plans',
                'customers',
                'print_templates',
                'payment_gateways',
                'daily_sales_summaries',
                'expenses',
                'hourly_active_sessions',
                'router_metric_samples',
                'router_snapshots',
                'config_components',
                'config_runs',
                'team_invitations',
                'settings',
                'activity_logs',
            ];

            $counts = [];
            foreach ($tables as $table) {
                $counts[$table] = DB::table($table)
                    ->where('team_id', $team->id)
                    ->delete();
            }

            if ($team->logo_path) {
                Storage::disk('local')->delete($team->logo_path);
            }

            $team->update([
                'settings' => null,
                'limits' => null,
                'receipt_counter' => 0,
                'logo_path' => null,
            ]);

            $router->delete();

            return $counts;
        });

        $activity->log('router.removed', $team, $request->user(), null, $meta + [
            'deleted' => $deleted,
        ]);

        return $this->success('Router removed and all tenant records deleted — the tenant is empty and ready to set up again. The MikroTik configuration was not changed; existing hotspot users keep working on the device. (Files under storage/app/tenants/'.$team->id.' remain on disk.)');
    }

    /**
     * Shared connect attempt for test-connection and reconnect:
     * auto-detects the driver (stored first, other real driver as
     * fallback), persists a detected driver change, and marks the
     * router online with fresh version/identity.
     *
     * @return array{ok: bool, message: string, error: string}
     */
    protected function attemptConnection(Router $router, Team $team, ?User $actor, ActivityLogger $activity): array
    {
        $detected = app(RouterDriverDetector::class)->detect($router);
        $info = $detected['info'];
        $driver = $detected['driver'];

        if ($driver === null) {
            $router->update(['status' => RouterStatus::Offline]);

            return ['ok' => false, 'message' => '', 'error' => $detected['error'] ?? 'unknown error'];
        }

        $detectedNote = '';

        if ($driver !== $router->driver) {
            $router->update(['driver' => $driver]);
            $activity->log('router.driver_detected', $team, $actor, $router, [
                'driver' => $driver->value,
            ]);
            $detectedNote = " Driver auto-detected: {$driver->value} (saved).";
        }

        $router->update([
            'status' => RouterStatus::Online,
            'last_seen_at' => now(),
            'version' => $info['version'] ?? $router->version,
            'identity' => $info['identity'] ?? $router->identity,
        ]);

        $board = $info['board-name'] ?? 'MikroTik';
        $version = $info['version'] ?? '?';
        $identity = $info['identity'] ?? '';

        return ['ok' => true, 'message' => "Connected: {$board} — RouterOS {$version} ({$identity})".$detectedNote, 'error' => ''];
    }

    public function loginPage(Request $request, HotspotLoginPageService $service): \Illuminate\Http\Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        $data = $request->validate([
            'base_url' => ['nullable', 'string', 'max:255'],
        ]);

        $baseUrl = $data['base_url'] ?? config('app.url');
        if (! str_starts_with((string) $baseUrl, 'http://') && ! str_starts_with((string) $baseUrl, 'https://')) {
            $baseUrl = 'http://'.$baseUrl;
        }

        $disposition = $request->boolean('preview')
            ? 'inline; filename="login.html"'
            : 'attachment; filename="login.html"';

        return response($service->generate($team, $router, (string) $baseUrl))
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Content-Disposition', $disposition);
    }

    /**
     * Router-hosted fallback hotspot pages (strategy B): either a
     * ZIP bundle of all five pages or a single inline preview.
     */
    public function fallbackPages(Request $request, HotspotFallbackPagesService $pages): \Illuminate\Http\Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $this->routerFor($team);

        $all = $pages->pages($team);
        $preview = $request->query('preview');

        if (is_string($preview) && $preview !== '') {
            abort_unless(isset($all[$preview]), 404);

            return response($all[$preview])
                ->header('Content-Type', 'text/html; charset=utf-8')
                ->header('Content-Disposition', 'inline; filename="'.$preview.'"');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'hotspot-fallback-');
        $zip = new \ZipArchive;
        abort_unless($zip->open($tmp, \ZipArchive::OVERWRITE) === true, 500, 'Could not create fallback pages archive.');

        foreach ($all as $name => $html) {
            $zip->addFromString($name, $html);
        }
        $zip->close();

        $contents = file_get_contents($tmp);
        unlink($tmp);
        abort_unless($contents !== false, 500, 'Could not read fallback pages archive.');

        return response($contents)
            ->header('Content-Type', 'application/zip')
            ->header('Content-Disposition', 'attachment; filename="hotspot-fallback-'.$team->slug.'.zip"');
    }

    public function import(Request $request, RouterImportService $importer): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        try {
            $counts = $importer->import($router, $request->user());
        } catch (\Throwable $e) {
            return $this->failure('Import failed: '.$e->getMessage());
        }

        return $this->success(
            "Import complete: {$counts['plans_created']} hotspot profile(s), {$counts['vouchers_created']} hotspot user(s), "
            ."{$counts['userman_plans_created']} User Manager profile(s), {$counts['userman_vouchers_created']} User Manager user(s) imported "
            ."({$counts['plans_skipped']} hotspot profile(s) and {$counts['vouchers_skipped']} hotspot user(s) already existed). "
            .'Set prices on imported plans before activating them.'
        );
    }

    public function kickSession(Request $request, RouterSessionSyncService $sync, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        $data = $request->validate([
            'source' => ['required', 'in:hotspot,userman'],
            'session_id' => ['nullable', 'required_if:source,hotspot', 'string', 'max:64'],
            'username' => ['nullable', 'required_if:source,userman', 'string', 'max:120'],
        ]);

        try {
            $kicked = $sync->kick($router, $data['source'], $data['session_id'] ?? null, $data['username'] ?? null);
        } catch (\Throwable $e) {
            return $this->failure('Kick failed: '.$e->getMessage());
        }

        if (! $kicked) {
            return $this->failure('Could not kick that session (not found on the router anymore?).');
        }

        $activity->log('router.session.kicked', $team, $request->user(), $router, [
            'source' => $data['source'],
            'session_id' => $data['session_id'] ?? null,
            'username' => $data['username'] ?? null,
        ]);

        $who = $data['username'] ?? $data['session_id'] ?? 'user';

        return $this->success($data['source'] === 'userman'
            ? "User Manager user disabled (session kicked): {$who}. Re-enable the account on the router if it should reconnect."
            : "Session kicked: {$who}.");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function activeSessions(Router $router, RouterClientFactory $factory): array
    {
        try {
            return app(RouterSessionSyncService::class)->listActiveSessions($router, $factory->make($router));
        } catch (\Throwable) {
            return [];
        }
    }

    public function resync(Request $request, RouterSessionSyncService $sync, RouterScanner $scanner): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $router = $this->routerFor($team);

        try {
            $counts = $sync->sync($router);
            $run = $scanner->scan($router, $request->user());
            $problems = collect($run->diff ?? [])->filter(fn ($c) => ($c['status'] ?? 'ok') !== 'ok')->count();
        } catch (\Throwable $e) {
            return $this->failure('Resync failed: '.$e->getMessage());
        }

        return $this->success(
            "Resync complete: {$counts['activated']} voucher(s) activated, {$counts['disabled']} disabled, {$counts['usage_updated']} usage figure(s) updated; "
            ."{$problems} config component(s) not OK — see the health checklist."
        );
    }

    public function scan(Request $request, RouterScanner $scanner): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $router = $this->routerFor($team);

        try {
            $scanner->scan($router, $request->user());
        } catch (RouterException $e) {
            return $this->failure('Scan failed: '.$e->getMessage());
        }

        return $this->success('Scan complete. See the health checklist below.');
    }

    public function apply(Request $request, RouterConfigApplier $applier): RedirectResponse|JsonResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterApply);
        $router = $this->routerFor($team);

        $data = $request->validate([
            'dry_run' => ['nullable', 'boolean'],
            'dhcp_range' => ['nullable', 'string', 'max:120'],
            'bridge_name' => ['nullable', 'string', 'max:64'],
            'lan_ports' => ['nullable', 'array'],
            'lan_ports.*' => ['string', 'max:32'],
            'lan_ip' => ['nullable', 'string', 'max:64'],
            'wan_interface' => ['nullable', 'string', 'max:64'],
            'hotspot_profile_name' => ['nullable', 'string', 'max:64'],
            'hotspot_server_name' => ['nullable', 'string', 'max:64'],
            'hotspot_dns' => ['nullable', 'string', 'max:255'],
            'dns_servers' => ['nullable', 'string', 'max:255'],
            'app_server_ip' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $applier->apply($router, $request->user(), $data, (bool) ($data['dry_run'] ?? false));
        } catch (\Throwable $e) {
            return $this->failure('Apply failed: '.$e->getMessage());
        }

        if ($request->boolean('dry_run')) {
            $changes = collect($result['diff'])->flatten(1)->count();

            return $this->success(
                "Dry run complete: {$changes} change(s) previewed below — nothing was applied to the router.",
                ['diff' => $result['diff']]
            );
        }

        $verification = $result['verification'];

        if (in_array($verification['status'], ['rolled-back', 'lockout-suspected'], true)) {
            return $this->failure('Apply verification failed: '.$verification['detail']);
        }

        if (! ($data['dry_run'] ?? false)) {
            $this->persistRouterSettings($team, $data);
        }

        $note = $verification['status'] === 'warning' ? ' Verification warning: '.$verification['detail'] : '';

        return $this->success('Config applied: '.implode(', ', $result['applied'] ?: ['no changes needed']).$note);
    }

    /**
     * Single-component repair: re-apply only one managed component
     * (snapshot first, same conflict guard as a full apply).
     */
    public function repair(Request $request, RouterConfigApplier $applier): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterApply);
        $router = $this->routerFor($team);

        $data = $request->validate([
            'component' => ['required', 'string', Rule::in(RouterConfigApplier::supportedComponents())],
            'dry_run' => ['nullable', 'boolean'],
            'dhcp_range' => ['nullable', 'string', 'max:120'],
            'bridge_name' => ['nullable', 'string', 'max:64'],
            'lan_ports' => ['nullable', 'array'],
            'lan_ports.*' => ['string', 'max:32'],
            'lan_ip' => ['nullable', 'string', 'max:64'],
            'wan_interface' => ['nullable', 'string', 'max:64'],
            'hotspot_profile_name' => ['nullable', 'string', 'max:64'],
            'hotspot_server_name' => ['nullable', 'string', 'max:64'],
            'hotspot_dns' => ['nullable', 'string', 'max:255'],
            'dns_servers' => ['nullable', 'string', 'max:255'],
            'app_server_ip' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $applier->apply($router, $request->user(), $data, (bool) ($data['dry_run'] ?? false), onlyComponents: [$data['component']]);
        } catch (\Throwable $e) {
            return $this->failure("Repair of {$data['component']} failed: ".$e->getMessage());
        }

        if ($data['dry_run'] ?? false) {
            $changes = collect($result['diff'])->flatten(1)->count();

            return $this->success(
                "Repair dry run for {$data['component']}: {$changes} change(s) previewed below — nothing was applied.",
                ['diff' => $result['diff']]
            );
        }

        $verification = $result['verification'];

        if (in_array($verification['status'], ['rolled-back', 'lockout-suspected'], true)) {
            return $this->failure("Repair verification failed for {$data['component']}: ".$verification['detail']);
        }

        if (! ($data['dry_run'] ?? false)) {
            $this->persistRouterSettings($team, $data);
        }

        $failedNote = $result['failed'] > 0 ? " ({$result['failed']} step(s) failed — see run log)" : '';
        $verifyNote = $verification['status'] === 'warning' ? ' Verification warning: '.$verification['detail'] : '';

        return $this->success("Component {$data['component']} repaired: ".implode(', ', $result['applied'] ?: ['already in sync']).$failedNote.$verifyNote);
    }

    /**
     * Roll managed objects back to a pre-apply state snapshot.
     * A fresh snapshot is taken first, so a rollback is reversible.
     */
    public function rollback(Request $request, string $current_team, RouterSnapshot $snapshot, RouterConfigApplier $applier, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($snapshot, $team);
        $this->ensurePermission($request, $team, TeamPermission::RouterApply);
        $router = $this->routerFor($team);

        try {
            $result = $applier->rollback($router, $request->user(), $snapshot);
        } catch (\Throwable $e) {
            return $this->failure('Rollback failed: '.$e->getMessage());
        }

        $failedNote = $result['failed'] > 0 ? " ({$result['failed']} step(s) failed — see the rollback run)" : '';

        return $this->success('Rolled back to snapshot #'.$snapshot->id.' ('.($snapshot->taken_at?->format('Y-m-d H:i') ?? 'earlier').'): '.implode(', ', $result['actions'] ?: ['no changes needed']).$failedNote);
    }

    /**
     * Download a snapshot payload (full /export text for manual
     * WebFig restore, or the state JSON used for managed rollback).
     */
    public function downloadSnapshot(Request $request, string $current_team, RouterSnapshot $snapshot): \Illuminate\Http\Response
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($snapshot, $team);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);
        $this->routerFor($team);

        return response($snapshot->payload)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="router-'.$snapshot->router_id.'-snapshot-'.$snapshot->id.'.txt"');
    }

    /**
     * Config-run history: scans, applies, repairs and rollbacks with
     * their recorded diffs/results (router operation log).
     */
    public function runs(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $user = $request->user();
        abort_unless(
            $user->hasTeamPermission($team, TeamPermission::RouterManage)
            || $user->hasTeamPermission($team, TeamPermission::ReportsView),
            403
        );

        $data = $request->validate([
            'type' => ['nullable', 'string', Rule::in(['scan', 'apply', 'repair', 'rollback', 'sync'])],
        ]);

        $router = $this->routerFor($team);

        $runs = ConfigRun::query()
            ->where('router_id', $router->id)
            ->when($data['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->with('user')
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (ConfigRun $run) => [
                'id' => $run->id,
                'type' => $run->type->value,
                'dryRun' => $run->dry_run,
                'result' => $run->result,
                'user' => $run->user_id ? $run->user->name : 'system',
                'createdAt' => $run->created_at?->toISOString(),
                'diff' => $run->diff,
            ]);

        return Inertia::render('router/runs', [
            'runs' => $runs,
            'type' => $data['type'] ?? '',
            'router' => [
                'host' => $router->host,
                'identity' => $router->identity,
            ],
        ]);
    }

    public function bootstrap(Request $request, BootstrapSnippetService $bootstrap): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::RouterManage);

        $data = $request->validate([
            'app_server_ip' => ['required', 'string', 'max:64'],
            'username' => ['nullable', 'string', 'max:60'],
            'identity' => ['nullable', 'string', 'max:64'],
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $bootstrap->generate(
            $data['app_server_ip'],
            $data['username'] ?? 'app-api',
            identity: $data['identity'] ?? null,
            timezone: $data['timezone'] ?? null,
        );

        return $this->success('Bootstrap snippet generated below. Save its password in the router form, then run it on the router.', ['bootstrap' => $result]);
    }

    /**
     * Persist the last-used network inputs under the team `router`
     * setting so repairs/scans reuse them (desired-state defaults).
     *
     * @param  array<string, mixed>  $data
     */
    protected function persistRouterSettings(Team $team, array $data): void
    {
        $keys = ['bridge_name', 'lan_ip', 'lan_ports', 'wan_interface', 'hotspot_profile_name', 'hotspot_server_name', 'hotspot_dns', 'dhcp_range', 'dns_servers', 'app_server_ip'];
        $incoming = array_filter(
            array_intersect_key($data, array_flip($keys)),
            fn ($v) => $v !== null && $v !== '' && $v !== [],
        );

        if ($incoming === []) {
            return;
        }

        $existing = $team->setting('router', []);
        $team->update(['settings' => array_merge($team->settings ?? [], [
            'router' => array_merge(is_array($existing) ? $existing : [], $incoming),
        ])]);
    }

    /**
     * Redirect back with a visible success toast + session flash
     * (and any extra flash payload such as a dry-run diff).
     *
     * @param  array<string, mixed>  $extraFlash
     */
    protected function success(string $message, array $extraFlash = []): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back()->with(array_merge(['success' => $message], $extraFlash));
    }

    /**
     * Redirect back with a visible error toast + validation error
     * so the failure reason is shown on the Router page.
     */
    protected function failure(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back()->withErrors(['router' => $message]);
    }

    /**
     * Last-24h load series (CPU %, memory %, traffic Mbps from
     * counter deltas), downsampled to at most ~120 points.
     *
     * @return array<int, array{at: string|null, cpu: int|null, memory: float|null, rxMbps: float|null, txMbps: float|null}>
     */
    protected function metricsSeries(Router $router): array
    {
        $samples = RouterMetricSample::query()
            ->where('router_id', $router->id)
            ->where('sampled_at', '>=', now()->subDay())
            ->orderBy('sampled_at')
            ->get();

        if ($samples->count() > 120) {
            $stride = (int) ceil($samples->count() / 120);
            $samples = $samples->values()->filter(fn ($s, $i) => $i % $stride === 0)->values();
        }

        $series = [];
        $prev = null;

        foreach ($samples as $sample) {
            $rxMbps = null;
            $txMbps = null;

            if ($prev && $sample->rx_bytes !== null && $prev->rx_bytes !== null && $sample->tx_bytes !== null && $prev->tx_bytes !== null) {
                $dt = max(1, $sample->sampled_at->diffInSeconds($prev->sampled_at));
                $rxDelta = max(0, $sample->rx_bytes - $prev->rx_bytes);
                $txDelta = max(0, $sample->tx_bytes - $prev->tx_bytes);
                $rxMbps = round($rxDelta * 8 / $dt / 1_000_000, 3);
                $txMbps = round($txDelta * 8 / $dt / 1_000_000, 3);
            }

            $series[] = [
                'at' => $sample->sampled_at?->toISOString(),
                'cpu' => $sample->cpu_load,
                'memory' => $sample->memory_used_pct !== null ? (float) $sample->memory_used_pct : null,
                'rxMbps' => $rxMbps,
                'txMbps' => $txMbps,
            ];

            $prev = $sample;
        }

        return $series;
    }

    /**
     * Live User Manager summary (counts + package profiles only —
     * never usernames/passwords). Null when the router has no
     * User Manager or is unreachable.
     *
     * @return array{users: int, activeUsers: int, disabledUsers: int, activeSessions: int, profiles: array<int, array{name: string, price: string, validity: string, shared: string}>}|null
     */
    protected function userManagerDetails(Router $router, RouterClientFactory $factory): ?array
    {
        try {
            $client = $factory->make($router);

            $users = $this->rowsAny($client, ['/tool/user-manager/user', '/user-manager/user']);
            $profiles = $this->rowsAny($client, ['/tool/user-manager/profile', '/user-manager/profile']);

            if ($users === null && $profiles === null) {
                return null;
            }

            $users ??= [];
            $profiles ??= [];

            $sessions = $this->rowsAny($client, ['/tool/user-manager/session', '/user-manager/session']) ?? [];

            return [
                'users' => count($users),
                'activeUsers' => count(array_filter($users, fn ($u) => ($u['active'] ?? null) === 'true')),
                'disabledUsers' => count(array_filter($users, fn ($u) => in_array($u['disabled'] ?? '', ['yes', 'true'], true))),
                'activeSessions' => count(array_filter($sessions, fn ($s) => ($s['active'] ?? null) === 'true')),
                'profiles' => array_map(fn (array $p) => [
                    'name' => ! empty($p['name-for-users']) ? (string) $p['name-for-users'] : (string) ($p['name'] ?? '?'),
                    'price' => (string) ($p['price'] ?? '-'),
                    'validity' => (string) ($p['validity'] ?? '-'),
                    'shared' => (string) ($p['override-shared-users'] ?? $p['shared-users'] ?? '-'),
                ], $profiles),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<int, array<string, mixed>>|null
     */
    protected function rowsAny(RouterClient $client, array $paths): ?array
    {
        foreach ($paths as $path) {
            try {
                $rows = $client->get($path);
                if (is_array($rows)) {
                    return array_values(array_filter($rows, 'is_array'));
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    protected function routerFor(Team $team): Router
    {
        return Router::query()->where('team_id', $team->id)->firstOrFail();
    }
}
