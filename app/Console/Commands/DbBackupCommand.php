<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Database backup to storage/app/backups/db (tenant-independent,
 * whole-app dump). MySQL/MariaDB via mysqldump, SQLite via file
 * copy. Retention prunes by --days.
 */
class DbBackupCommand extends Command
{
    protected $signature = 'db:backup {--days=14 : Prune backups older than N days}';

    protected $description = 'Dump the application database to storage/app/backups/db';

    public function handle(): int
    {
        $connection = config('database.default');
        $config = config('database.connections.'.$connection, []);
        $dir = 'backups/db';
        $stamp = now()->format('Ymd-His');

        if ($connection === 'sqlite') {
            $path = $config['database'] ?? null;

            if (! $path || $path === ':memory:' || ! file_exists($path)) {
                $this->warn('SQLite database is in-memory or missing — skipping backup.');

                return self::SUCCESS;
            }

            $target = $dir.'/database-'.$stamp.'.sqlite';
            $contents = file_get_contents($path);
            if ($contents === false) {
                $this->error("Could not read SQLite database at {$path}.");

                return self::FAILURE;
            }
            Storage::disk('local')->put($target, $contents);
            $this->info("Saved {$target}");
        } elseif (in_array($connection, ['mysql', 'mariadb'], true)) {
            $target = $dir.'/database-'.$stamp.'.sql';
            $fullPath = Storage::disk('local')->path($target);
            @mkdir(dirname($fullPath), 0775, true);

            $command = sprintf(
                'mysqldump --host=%s --port=%s --user=%s --single-transaction --no-tablespaces %s > %s',
                escapeshellarg((string) ($config['host'] ?? '127.0.0.1')),
                escapeshellarg((string) ($config['port'] ?? 3306)),
                escapeshellarg((string) ($config['username'] ?? 'root')),
                escapeshellarg((string) ($config['database'] ?? '')),
                escapeshellarg($fullPath),
            );

            $process = Process::fromShellCommandline($command, null, [
                'MYSQL_PWD' => (string) ($config['password'] ?? ''),
            ]);
            $process->setTimeout(600);
            $process->run();

            if (! $process->isSuccessful()) {
                $this->error('mysqldump failed: '.$process->getErrorOutput());

                return self::FAILURE;
            }

            $this->info("Saved {$target}");
        } else {
            $this->warn("DB backup not implemented for connection [{$connection}].");

            return self::SUCCESS;
        }

        $this->prune($dir, (int) $this->option('days'));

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
