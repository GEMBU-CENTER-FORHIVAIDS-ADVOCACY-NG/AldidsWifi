<?php

use App\Models\ActivityLog;
use App\Models\Router;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

test('router export backup stores per-tenant exports', function () {
    Storage::fake('local');
    [$team] = tenantWithUser();
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);

    $this->artisan('backup:router-export')->assertSuccessful();

    $files = Storage::disk('local')->files("tenants/{$team->id}/backups/routers");
    expect($files)->not->toBeEmpty()
        ->and(str_contains($files[0], 'router-'.$router->id))->toBeTrue();
});

test('db backup runs cleanly on sqlite memory', function () {
    $this->artisan('db:backup')->assertSuccessful();
});

test('logs prune removes activity logs older than the retention window', function () {
    [$team, $user] = tenantWithUser();

    $old = ActivityLog::create([
        'team_id' => $team->id, 'user_id' => $user->id, 'action' => 'old.action',
    ]);
    $old->forceFill(['created_at' => now()->subDays(120), 'updated_at' => now()->subDays(120)])->saveQuietly();
    $recent = ActivityLog::create([
        'team_id' => $team->id, 'user_id' => $user->id, 'action' => 'recent.action',
    ]);

    $this->artisan('logs:prune', ['--days' => 90])->assertSuccessful();

    expect(ActivityLog::find($old->id))->toBeNull()
        ->and(ActivityLog::find($recent->id))->not->toBeNull();
});

test('installer creates a platform admin once and does not reset it without force', function () {
    $this->artisan('aldidswifi:install', [
        '--admin-email' => 'boss@install.test',
        '--admin-password' => 'first-password-1',
    ])->assertSuccessful();

    expect(Auth::attempt(['email' => 'boss@install.test', 'password' => 'first-password-1']))->toBeTrue();
    expect(User::where('email', 'boss@install.test')->first()->is_platform_admin)->toBeTrue();

    Auth::logout();

    $this->artisan('aldidswifi:install', [
        '--admin-email' => 'boss@install.test',
        '--admin-password' => 'second-password-2',
    ])->assertSuccessful();

    expect(Auth::attempt(['email' => 'boss@install.test', 'password' => 'first-password-1']))->toBeTrue();
    Auth::logout();
    expect(Auth::attempt(['email' => 'boss@install.test', 'password' => 'second-password-2']))->toBeFalse();
});
