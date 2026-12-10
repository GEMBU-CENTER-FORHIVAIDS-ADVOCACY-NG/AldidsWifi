<?php

namespace App\Console\Commands;

use App\Models\Router;
use App\Router\RouterClientFactory;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class BackupRouterExportCommand extends Command
{
    protected $signature = 'backup:router-export {--days=14 : Prune exports older than N days}';

    protected $description = 'Export every tenant router config (/export) to tenant-namespaced backup storage';

    public function handle(RouterClientFactory $factory, TenantContext $context): int
    {
        $routers = Router::query()->withoutGlobalScope('tenant')->with('tenant')->orderBy('team_id')->get();

        foreach ($routers as $router) {
            $context->run($router->tenant, function () use ($factory, $router) {
                try {
                    $export = $factory->make($router)->export();
                } catch (\Throwable $e) {
                    $this->warn("{$router->host}: export failed — {$e->getMessage()}");

                    return;
                }

                $dir = $router->tenant->storagePath('backups/routers');
                $file = $dir.'/router-'.$router->id.'-'.now()->format('Ymd-His').'.txt';
                Storage::disk('local')->put($file, $export);
                $this->info("{$router->host}: saved {$file}");

                $this->prune($dir, (int) $this->option('days'));
            });
        }

        return self::SUCCESS;
    }

    protected function prune(string $dir, int $days): void
    {
        if ($days <= 0) {
            return;
        }

        $cutoff = now()->subDays($days)->timestamp;

        foreach (Storage::disk('local')->files($dir) as $file) {
            if (Storage::disk('local')->lastModified($file) < $cutoff) {
                Storage::disk('local')->delete($file);
            }
        }
    }
}
