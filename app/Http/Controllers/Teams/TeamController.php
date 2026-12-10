<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\CreateTeam;
use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\DeleteTeamRequest;
use App\Http\Requests\Teams\SaveTeamRequest;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    /**
     * Display a listing of the user's teams.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('teams/index', [
            'teams' => $user->toUserTeams(includeCurrent: true),
        ]);
    }

    /**
     * Store a newly created team.
     */
    public function store(SaveTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        Gate::authorize('create', Team::class);

        $team = $createTeam->handle($request->user(), $request->validated('name'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team created.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Show the team edit page.
     */
    public function edit(Request $request, Team $team): Response
    {
        Gate::authorize('view', $team);

        $user = $request->user();

        return Inertia::render('teams/edit', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'isPersonal' => $team->is_personal,
                'currency' => $team->currency,
                'timezone' => $team->timezone,
                'locale' => $team->locale,
                'status' => $team->status->value,
                'taxPct' => $team->setting('tax_pct', 0),
                'supportPhone' => $team->setting('support_phone'),
                'receiptFooter' => $team->setting('receipt_footer'),
                'portalWelcome' => $team->setting('portal_welcome'),
                'bankDetails' => $team->setting('bank_details'),
                'ssid' => $team->setting('ssid'),
                'transferRequiresConfirmation' => (bool) $team->setting('transfer_requires_confirmation', false),
                'requireOpenShift' => (bool) $team->setting('require_open_shift', false),
                'portalOfflinePayment' => (bool) $team->setting('portal_offline_payment', false),
                'posAutoPrint' => (string) $team->setting('pos_auto_print', 'none'),
                'macBindingEnabled' => (bool) $team->setting('mac_binding_enabled', false),
                'logoUrl' => $team->logo_path ? route('teams.logo.show', ['tenant' => $team->slug]) : null,
                'maxStaff' => $team->limits['max_staff'] ?? null,
                'maxVouchers' => $team->limits['max_vouchers'] ?? null,
            ],
            'members' => $team->members()->get()->map(function (User $member) {
                /** @var Membership $membership */
                $membership = $member->getRelation('pivot');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'avatar' => $member->avatar ?? null,
                    'role' => $membership->role->value,
                    'role_label' => $membership->role->label(),
                ];
            }),
            'invitations' => $team->invitations()
                ->whereNull('accepted_at')
                ->get()
                ->map(fn ($invitation) => [
                    'code' => $invitation->code,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'role_label' => $invitation->role->label(),
                    'created_at' => $invitation->created_at->toISOString(),
                ]),
            'permissions' => $user->toTeamPermissions($team),
            'availableRoles' => TeamRole::assignable(),
            'permissionMatrix' => TeamRole::permissionMatrix($team),
            'allPermissions' => collect(TeamPermission::cases())
                ->map(fn (TeamPermission $p) => ['value' => $p->value, 'label' => $p->label()])
                ->values(),
            'canEditRolePermissions' => $request->user()->teamRole($team) === TeamRole::Owner,
        ]);
    }

    /**
     * Update the specified team.
     */
    public function update(SaveTeamRequest $request, Team $team): RedirectResponse
    {
        Gate::authorize('update', $team);

        $attributes = $request->tenantAttributes();

        $team = DB::transaction(function () use ($request, $team, $attributes) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();

            $team->update(array_merge(
                ['name' => $request->validated('name')],
                $attributes['columns'],
                ['settings' => array_merge($team->settings ?? [], $attributes['settings']), 'limits' => array_merge($team->limits ?? [], $attributes['limits'] ?? [])],
            ));

            return $team;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Switch the user's current team.
     */
    /**
     * Owner-customizable per-role permissions (settings.role_permissions).
     * Owners always keep full access; only the team owner may edit.
     */
    public function updateRolePermissions(Request $request, Team $team, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('update', $team);
        abort_unless($request->user()->teamRole($team) === TeamRole::Owner, 403, 'Only the team owner can adjust role permissions.');

        $allValues = array_column(TeamPermission::cases(), 'value');
        $editableRoles = ['admin', 'cashier', 'member', 'viewer', 'reseller'];

        $data = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => ['array'],
            'permissions.*.*' => ['string', Rule::in($allValues)],
        ]);

        $existing = $team->setting('role_permissions', []);
        $existing = is_array($existing) ? $existing : [];
        $updated = [];

        foreach ($data['permissions'] as $role => $permissions) {
            if (! in_array($role, $editableRoles, true)) {
                continue;
            }
            $updated[$role] = array_values(array_unique(array_intersect((array) $permissions, $allValues)));
        }

        $team->update(['settings' => array_merge($team->settings ?? [], [
            'role_permissions' => array_merge($existing, $updated),
        ])]);

        $activity->log('team.role_permissions_updated', $team, $request->user(), $team, [
            'roles' => array_keys($updated),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role permissions updated.')]);

        return back()->with('success', __('Role permissions updated.'));
    }

    /**
     * Upload the tenant logo (tenant-namespaced private storage).
     * Used on voucher cards, receipts, print templates and the portal.
     * SVG is deliberately not accepted (served inline would be an XSS
     * risk); PNG is preferred (also the only format ESC/POS raster
     * printing can use directly).
     */
    public function updateLogo(Request $request, Team $team, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('update', $team);

        $data = $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $file = $data['logo'];
        $path = $file->storeAs(
            $team->storagePath('logo'),
            'logo-'.Str::random(12).'.'.$file->getClientOriginalExtension(),
            'local',
        );

        if ($team->logo_path) {
            Storage::disk('local')->delete($team->logo_path);
        }

        $team->update(['logo_path' => $path]);

        $activity->log('team.logo_updated', $team, $request->user(), $team);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Logo updated.')]);

        return back()->with('success', __('Logo updated.'));
    }

    public function removeLogo(Request $request, Team $team, ActivityLogger $activity): RedirectResponse
    {
        Gate::authorize('update', $team);

        if ($team->logo_path) {
            Storage::disk('local')->delete($team->logo_path);
            $team->update(['logo_path' => null]);
        }

        $activity->log('team.logo_removed', $team, $request->user(), $team);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Logo removed.')]);

        return back()->with('success', __('Logo removed.'));
    }

    /**
     * Public tenant logo by slug (business branding shown on the
     * portal and print views). 404 when the tenant has no logo.
     */
    public function showLogo(string $tenant): \Symfony\Component\HttpFoundation\Response
    {
        $team = Team::where('slug', $tenant)->firstOrFail();
        abort_if(! $team->logo_path, 404);
        abort_unless(Storage::disk('local')->exists($team->logo_path), 404);

        return Storage::disk('local')
            ->response($team->logo_path, null, [
                'Cache-Control' => 'public, max-age=3600',
            ]);
    }

    public function switch(Request $request, Team $team): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 403);

        $request->user()->switchTeam($team);

        return back();
    }

    /**
     * Leave the specified team.
     */
    public function leave(Request $request, Team $team): RedirectResponse
    {
        Gate::authorize('leave', $team);

        $user = $request->user();

        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        $team->memberships()
            ->where('user_id', $user->id)
            ->delete();

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You left the team ":name"', ['name' => $team->name])]);

        return to_route('teams.index');
    }

    /**
     * Delete the specified team.
     */
    public function destroy(DeleteTeamRequest $request, Team $team): RedirectResponse
    {
        $user = $request->user();
        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        DB::transaction(function () use ($user, $team) {
            User::where('current_team_id', $team->id)
                ->where('id', '!=', $user->id)
                ->each(fn (User $affectedUser) => $affectedUser->switchTeam($affectedUser->personalTeam()));

            $team->invitations()->delete();
            $team->memberships()->delete();
            $team->delete();
        });

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team deleted.')]);

        return to_route('teams.index');
    }
}
