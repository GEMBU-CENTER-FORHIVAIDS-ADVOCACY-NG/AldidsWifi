<?php

namespace App\Http\Controllers\Platform;

use App\Actions\Teams\CreateTeam;
use App\Enums\PrintTemplateType;
use App\Enums\SaleStatus;
use App\Enums\TeamStatus;
use App\Http\Controllers\Controller;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\PrintTemplate;
use App\Models\Router;
use App\Models\Sale;
use App\Models\Team;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\PrintTemplateLayout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TenantController extends Controller
{
    public function index(Request $request): Response
    {
        $tenants = Team::query()
            ->withCount(['members', 'plans'])
            ->with('router')
            ->latest('id')
            ->get()
            ->map(fn (Team $team) => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'status' => $team->status->value,
                'currency' => $team->currency,
                'membersCount' => $team->members_count,
                'plansCount' => $team->plans_count,
                'routerStatus' => $team->router?->status->value,
                'routerHost' => $team->router?->host,
                'activeSessions' => (int) (TenantSetting::getValue($team->id, 'last_active_sessions') ?? 0),
                'ownerId' => $team->owner()?->id,
                'ownerName' => $team->owner()?->name,
                'todayRevenue' => Sale::query()->withoutGlobalScope('tenant')
                    ->where('team_id', $team->id)
                    ->where('status', SaleStatus::Paid->value)
                    ->whereDate('created_at', today())
                    ->sum('total'),
            ]);

        $totals = [
            'tenants' => Team::count(),
            'suspended' => Team::where('status', TeamStatus::Suspended->value)->count(),
            'routersOnline' => Router::withoutGlobalScope('tenant')->where('status', 'online')->count(),
            'revenueToday' => Sale::withoutGlobalScope('tenant')
                ->where('status', SaleStatus::Paid->value)
                ->whereDate('created_at', today())
                ->sum('total'),
            'activeSessions' => (int) TenantSetting::withoutGlobalScopes()
                ->where('key', 'last_active_sessions')
                ->pluck('value')
                ->sum(fn ($v) => is_numeric($v) ? (int) $v : 0),
        ];

        return Inertia::render('platform/tenants', [
            'tenants' => $tenants,
            'totals' => $totals,
        ]);
    }

    public function updateStatus(Request $request, int $tenant, ActivityLogger $activity): RedirectResponse
    {
        $tenant = Team::findOrFail($tenant);

        $data = $request->validate([
            'status' => ['required', 'in:active,suspended,trial'],
        ]);

        $tenant->update(['status' => $data['status']]);
        $activity->log('platform.tenant.status', $tenant, $request->user(), $tenant, ['status' => $data['status']]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant status updated.']);

        return back()->with('success', 'Tenant status updated.');
    }

    /**
     * Impersonate a tenant user (platform admins only, via route
     * middleware). Audited; a visible banner is shown to the admin
     * for the whole session (see HandleInertiaRequests).
     */
    public function impersonate(Request $request, User $user, ActivityLogger $activity): RedirectResponse
    {
        $admin = User::findOrFail((int) $request->user()->getAuthIdentifier());
        abort_if($user->is_platform_admin, 403, 'Platform admins cannot be impersonated.');
        abort_if($user->id === $admin->id, 403, 'You cannot impersonate yourself.');

        $activity->log('platform.impersonate.start', $user->currentTeam, $admin, $user, [
            'target_email' => $user->email,
        ]);

        $targetTeam = $user->currentTeam ?? $user->fallbackTeam();

        Auth::login($user);
        $request->session()->put('impersonator_id', $admin->id);
        $request->session()->regenerate();

        Inertia::flash('toast', ['type' => 'warning', 'message' => "You are now impersonating {$user->name}."]);

        // Land explicitly on the TARGET user's team dashboard. A bare
        // route('dashboard') resolves {current_team} from URL defaults
        // of the admin's session (their own team), which the target
        // user is not a member of — hence the old 403 on first load.
        if ($targetTeam) {
            $user->switchTeam($targetTeam);

            return redirect()->to('/'.$targetTeam->slug.'/dashboard');
        }

        return redirect()->route('platform.tenants.index');
    }

    public function stopImpersonation(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $adminId = $request->session()->get('impersonator_id');
        abort_unless($adminId, 403, 'No impersonation session is active.');

        $admin = User::findOrFail((int) $adminId);
        $target = User::findOrFail((int) $request->user()->getAuthIdentifier());

        $activity->log('platform.impersonate.stop', $target->currentTeam, $admin, $target, [
            'target_email' => $target->email,
        ]);

        Auth::login($admin);
        $request->session()->forget('impersonator_id');
        $request->session()->regenerate();

        if ($admin->currentTeam) {
            $admin->switchTeam($admin->currentTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Impersonation ended. Welcome back.']);

        return redirect()->route('platform.tenants.index');
    }

    public function settingsEdit(): Response
    {
        return Inertia::render('platform/settings', [
            'values' => [
                'default_currency' => PlatformSetting::get('default_currency', 'NGN'),
                'default_timezone' => PlatformSetting::get('default_timezone', 'Africa/Lagos'),
                'default_locale' => PlatformSetting::get('default_locale', 'en'),
                'new_tenant_status' => PlatformSetting::get('new_tenant_status', 'trial'),
                'default_max_staff' => PlatformSetting::get('default_max_staff'),
                'default_max_vouchers' => PlatformSetting::get('default_max_vouchers'),
                'default_template_type' => PlatformSetting::get('default_template_type'),
            ],
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function settingsUpdate(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $data = $request->validate([
            'default_currency' => ['required', 'string', 'size:3'],
            'default_timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'default_locale' => ['required', 'string', 'max:16'],
            'new_tenant_status' => ['required', Rule::in(['active', 'trial', 'suspended'])],
            'default_max_staff' => ['nullable', 'integer', 'min:0'],
            'default_max_vouchers' => ['nullable', 'integer', 'min:0'],
            'default_template_type' => ['nullable', Rule::in(['a4_grid', 'thermal_receipt', 'thermal_voucher'])],
        ]);

        $data['default_currency'] = strtoupper($data['default_currency']);

        foreach ($data as $key => $value) {
            PlatformSetting::set($key, $value);
        }

        $activity->log('platform.settings_updated', null, $request->user(), null, [
            'keys' => array_keys($data),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Global platform settings saved.']);

        return back()->with('success', 'Global platform settings saved.');
    }

    public function edit(int $tenant): Response
    {
        $tenant = Team::withCount(['members', 'plans'])->with('router')->findOrFail($tenant);

        return Inertia::render('platform/tenant-edit', [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status->value,
                'currency' => $tenant->currency,
                'timezone' => $tenant->timezone,
                'locale' => $tenant->locale,
                'isPersonal' => $tenant->is_personal,
                'maxStaff' => $tenant->limits['max_staff'] ?? null,
                'maxVouchers' => $tenant->limits['max_vouchers'] ?? null,
                'membersCount' => $tenant->members_count,
                'plansCount' => $tenant->plans_count,
                'routerStatus' => $tenant->router?->status->value,
                'routerHost' => $tenant->router?->host,
            ],
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function updateDetails(Request $request, int $tenant, ActivityLogger $activity): RedirectResponse
    {
        $tenant = Team::findOrFail($tenant);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'currency' => ['required', 'string', 'size:3'],
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'locale' => ['required', 'string', 'max:16'],
            'max_staff' => ['nullable', 'integer', 'min:0'],
            'max_vouchers' => ['nullable', 'integer', 'min:0'],
        ]);

        $limits = $tenant->limits ?? [];
        foreach (['max_staff', 'max_vouchers'] as $key) {
            if (array_key_exists($key, $data)) {
                if ($data[$key] === null) {
                    unset($limits[$key]);
                } else {
                    $limits[$key] = (int) $data[$key];
                }
            }
        }

        $tenant->update([
            'name' => $data['name'],
            'currency' => strtoupper($data['currency']),
            'timezone' => $data['timezone'],
            'locale' => $data['locale'],
            'limits' => $limits !== [] ? $limits : null,
        ]);

        $activity->log('platform.tenant.updated', $tenant, $request->user(), $tenant, [
            'currency' => $tenant->currency,
            'timezone' => $tenant->timezone,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant updated.']);

        return redirect()->route('platform.tenants.index');
    }

    /**
     * Soft-delete a tenant (data retained for recovery). The acting
     * admin's own current team cannot be deleted from here.
     */
    public function destroy(Request $request, int $tenant, ActivityLogger $activity): RedirectResponse
    {
        $tenant = Team::findOrFail($tenant);

        abort_if((int) $request->user()->current_team_id === $tenant->id, 422, 'You cannot delete your own team from the platform console.');

        $activity->log('platform.tenant.deleted', $tenant, $request->user(), $tenant, [
            'slug' => $tenant->slug,
        ]);

        $tenant->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Tenant \"{$tenant->name}\" deleted."]);

        return redirect()->route('platform.tenants.index');
    }

    public function create(): Response
    {
        return Inertia::render('platform/onboard');
    }

    /**
     * Onboarding wizard (single-page, sectioned): tenant → owner →
     * router (optional) → first plan (optional) → Paystack key (optional).
     */
    public function store(Request $request, ActivityLogger $activity, CreateTeam $createTeam): RedirectResponse
    {
        $data = $request->validate([
            'tenant_name' => ['required', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'suspended', 'trial'])],
            'currency' => ['nullable', 'string', 'size:3'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:8', 'max:255'],
            'router_host' => ['nullable', 'string', 'max:255'],
            'router_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'router_driver' => ['nullable', Rule::in(['rest', 'binary_api'])],
            'router_username' => ['nullable', 'string', 'max:120'],
            'router_password' => ['nullable', 'string', 'max:255'],
            'router_use_ssl' => ['nullable', 'boolean'],
            'plan_name' => ['nullable', 'string', 'max:120', 'required_with:plan_price'],
            'plan_price' => ['nullable', 'numeric', 'min:0'],
            'plan_rate' => ['nullable', 'string', 'max:40'],
            'paystack_secret' => ['nullable', 'string', 'max:255'],
        ]);

        $team = DB::transaction(function () use ($data, $createTeam) {
            $owner = User::create([
                'name' => $data['owner_name'],
                'email' => $data['owner_email'],
                'email_verified_at' => now(),
                'password' => Hash::make($data['owner_password']),
            ]);

            $team = $createTeam->handle($owner, $data['tenant_name']);
            $limits = array_filter([
                'max_staff' => PlatformSetting::get('default_max_staff'),
                'max_vouchers' => PlatformSetting::get('default_max_vouchers'),
            ], fn ($v) => $v !== null);

            $team->update(array_filter([
                'status' => $data['status'] ?? PlatformSetting::get('new_tenant_status', 'trial'),
                'currency' => strtoupper($data['currency'] ?? PlatformSetting::get('default_currency', 'NGN')),
                'timezone' => $data['timezone'] ?? PlatformSetting::get('default_timezone', 'Africa/Lagos'),
                'locale' => PlatformSetting::get('default_locale', 'en'),
                'limits' => $limits !== [] ? $limits : null,
            ], fn ($v) => $v !== null));

            $defaultTemplateType = PlatformSetting::get('default_template_type');

            if (is_string($defaultTemplateType) && PrintTemplateType::tryFrom($defaultTemplateType)) {
                PrintTemplate::create([
                    'team_id' => $team->id,
                    'name' => 'Default template',
                    'type' => $defaultTemplateType,
                    'layout' => PrintTemplateLayout::normalize(null),
                    'is_default' => true,
                ]);
            }

            if (! empty($data['router_host'])) {
                Router::create([
                    'team_id' => $team->id,
                    'host' => $data['router_host'],
                    'port' => $data['router_port'] ?? (($data['router_driver'] ?? 'binary_api') === 'rest' ? 443 : 8728),
                    'driver' => $data['router_driver'] ?? 'binary_api',
                    'username' => $data['router_username'] ?? 'admin',
                    'password' => $data['router_password'] ?? '',
                    'use_ssl' => (bool) ($data['router_use_ssl'] ?? (($data['router_driver'] ?? 'binary_api') === 'rest')),
                ]);
            }

            if (! empty($data['plan_name']) && isset($data['plan_price'])) {
                Plan::create([
                    'team_id' => $team->id,
                    'name' => $data['plan_name'],
                    'price' => round((float) $data['plan_price'], 2),
                    'currency' => $team->currency,
                    'rate_limit' => $data['plan_rate'] ?? null,
                    'router_profile_name' => Str::slug($data['plan_name']).'-profile',
                    'active' => true,
                    'source' => 'app',
                ]);
            }

            if (! empty($data['paystack_secret'])) {
                PaymentGateway::create([
                    'team_id' => $team->id,
                    'provider' => 'paystack',
                    'enabled' => true,
                    'mode' => str_contains($data['paystack_secret'], '_live_') ? 'live' : 'test',
                    'secret_key' => $data['paystack_secret'],
                ]);
            }

            return $team;
        });

        $activity->log('platform.tenant.created', $team, $request->user(), $team, [
            'owner_email' => $data['owner_email'],
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Tenant \"{$team->name}\" created. Owner can now log in and connect their MikroTik."]);

        return redirect()->route('platform.tenants.index');
    }
}
