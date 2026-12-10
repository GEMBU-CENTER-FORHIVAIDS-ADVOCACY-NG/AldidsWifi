<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $shared = parent::share($request);

        // Merge plain session flash (success/diff/bootstrap/sale) into
        // the flash prop so pages can render persistent banners.
        // Inertia::flash() data (e.g. toast) arrives separately and is
        // consumed by the client-side toast hook.
        $sessionFlash = array_filter([
            'success' => $request->session()->get('success'),
            'diff' => $request->session()->get('diff'),
            'bootstrap' => $request->session()->get('bootstrap'),
            'sale' => $request->session()->get('sale'),
        ], fn ($value) => $value !== null);

        return [
            ...$shared,
            'flash' => array_merge(is_array($shared['flash'] ?? null) ? $shared['flash'] : [], $sessionFlash),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'impersonation' => ($adminId = $request->session()->get('impersonator_id')) && $user
                ? ['adminName' => User::find((int) $adminId)?->name, 'targetName' => User::find((int) auth()->id())?->name]
                : null,
            'currentTeam' => fn () => $user?->currentTeam ? $user->toUserTeam($user->currentTeam) : null,
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true) ?? [],
        ];
    }
}
