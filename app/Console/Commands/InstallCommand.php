<?php

namespace App\Console\Commands;

use App\Actions\Teams\CreateTeam;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * First-run installer: migrations, APP_KEY, storage link, and the
 * first platform admin. Idempotent — re-running does not reset the
 * admin password unless --force is given.
 */
class InstallCommand extends Command
{
    protected $signature = 'aldidswifi:install
        {--admin-email=admin@aldidswifi.test : Platform admin email}
        {--admin-name=Platform Admin : Platform admin display name}
        {--admin-password= : Platform admin password (generated if omitted)}
        {--url= : Set APP_URL in .env to this value}
        {--force : Reset the admin password even if the account exists}';

    protected $description = 'First-run installer: migrate, APP_KEY, storage link, platform admin';

    public function handle(CreateTeam $createTeam): int
    {
        $this->info('AldidsWifi installer');

        if (empty(config('app.key'))) {
            $this->info('Generating APP_KEY…');
            $this->call('key:generate', ['--force' => true]);
        }

        $this->info('Running migrations…');
        $this->call('migrate', ['--force' => true]);

        if (! file_exists(public_path('storage'))) {
            $this->info('Linking storage…');
            $this->call('storage:link');
        }

        if ($url = $this->option('url')) {
            $envPath = base_path('.env');
            $contents = file_get_contents($envPath);
            if ($contents === false) {
                $this->error('Could not read .env to set APP_URL.');

                return self::FAILURE;
            }
            $updated = preg_replace('/^APP_URL=.*$/m', 'APP_URL='.$url, $contents, 1, $count) ?? $contents;
            if ($count === 0) {
                $updated = rtrim($contents)."\nAPP_URL={$url}\n";
            }
            file_put_contents($envPath, $updated);
            config(['app.url' => $url]);
            $this->info("APP_URL set to {$url}");
        }

        $email = (string) $this->option('admin-email');
        $generated = empty($this->option('admin-password'));
        $password = $generated ? 'Adm-'.Str::random(14) : (string) $this->option('admin-password');

        $admin = User::where('email', $email)->first();

        if ($admin && ! $this->option('force')) {
            $this->warn("Platform admin {$email} already exists — skipping (use --force to reset its password).");
        } else {
            if (! $admin) {
                $admin = User::create([
                    'name' => (string) $this->option('admin-name'),
                    'email' => $email,
                    'email_verified_at' => now(),
                    'password' => Hash::make($password),
                ]);
                $admin->update(['is_platform_admin' => true]);
                // Personal team so the admin can use tenant-scoped pages.
                $createTeam->handle($admin, $admin->name."'s Team", true);
                $this->info("Created platform admin {$email}.");
            } else {
                $admin->update([
                    'password' => Hash::make($password),
                    'is_platform_admin' => true,
                    'email_verified_at' => now(),
                ]);
                $this->info("Reset platform admin {$email} password.");
            }

            if ($generated) {
                $this->line('Generated admin password (save it now): <info>'.$password.'</info>');
            }
        }

        PlatformSetting::seedDefaults();
        $this->info('Seeded global platform settings (Platform → Global settings).');

        $this->newLine();
        $this->info('Next steps:');
        $this->line('  1. Start workers:  php artisan queue:work (or deploy/systemd units)');
        $this->line('  2. Scheduler:      php artisan schedule:run via cron/systemd timer');
        $this->line('  3. Log in as the platform admin and create your first tenant (Platform → New tenant).');

        return self::SUCCESS;
    }
}
