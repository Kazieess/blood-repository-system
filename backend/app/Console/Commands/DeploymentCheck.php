<?php

namespace App\Console\Commands;

use App\Support\RepositoryConfiguration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DeploymentCheck extends Command
{
    protected $signature = 'repository:deployment-check {--local : Check local operations instead of production settings}';

    protected $description = 'Read-only deployment configuration checks; never prints configuration values or secrets';

    public function handle(): int
    {
        $checks = $this->option('local') ? [
            'Local environment selected' => app()->environment('local'),
        ] : [
            'Production environment selected' => app()->environment('production'),
            'Debug output disabled' => ! config('app.debug'),
            'HTTPS application origin without path or credentials' => RepositoryConfiguration::productionOriginValid(),
            'Secure HTTP-only session cookies' => config('session.secure') && config('session.http_only'),
            'Intended MySQL connection selected' => config('database.default') === 'mysql' && config('database.connections.mysql.driver') === 'mysql',
            'Persistent session driver' => ! in_array(config('session.driver'), ['array', 'null', null], true),
            'Persistent scheduler cache' => ! in_array(config('cache.default'), ['array', 'null', null], true),
        ];
        $checks += [
            'Application key configured' => filled(config('app.key')),
            'Storage and bootstrap cache writable' => is_writable(storage_path()) && is_writable(base_path('bootstrap/cache')),
        ];
        try {
            DB::select('SELECT 1');
            $checks['Database reachable'] = true;
            $ran = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
            $files = array_map(fn ($file) => pathinfo($file, PATHINFO_FILENAME), glob(database_path('migrations/*.php')) ?: []);
            $checks['All application migrations applied'] = array_diff($files, $ran) === [];
        } catch (\Throwable) {
            $checks['Database reachable and migrations applied'] = false;
        }
        $checks['Scheduler heartbeat within five minutes'] = $this->recent('repository.scheduler_heartbeat');
        $checks['Stock reconciliation succeeded within five minutes'] = $this->recent('repository.stock_reconciled_at');
        if (config('repository.password_reset_email')) {
            $checks['Recovery email configuration'] = RepositoryConfiguration::recoveryEnabled();
        } else {
            $this->line('Recovery email is disabled. Staff can request administrator assistance.');
        }
        if (config('repository.backup_at') !== null) {
            $checks['Backup schedule uses SQLite and a valid Philippine time'] = RepositoryConfiguration::backupTime() !== null;
            if (RepositoryConfiguration::backupTime() !== null) {
                $checks['SQLite database fits configured snapshot capacity'] = $this->snapshotFits();
            }
        } else {
            $this->line(config('database.default') === 'mysql'
                ? 'Use a separately verified MySQL backup and restore process. Leave REPOSITORY_BACKUP_AT unset.'
                : 'Daily local snapshots are disabled. Set REPOSITORY_BACKUP_AT after the schedule is approved.');
        }
        $this->table(['Configuration check', 'Result'], collect($checks)->map(fn ($pass, $name) => [$name, $pass ? 'PASS' : 'NOT READY'])->values()->all());
        $this->line('Configuration checks only. Hosting, TLS, MySQL recovery, offsite storage, mail delivery, load and browser acceptance require separate evidence.');

        return in_array(false, array_values($checks), true) ? self::FAILURE : self::SUCCESS;
    }

    private function snapshotFits(): bool
    {
        try {
            $pages = (int) DB::scalar('PRAGMA page_count');
            $free = (int) DB::scalar('PRAGMA freelist_count');
            $size = (int) DB::scalar('PRAGMA page_size');

            return $size > 0 && $pages > $free && ($pages - $free) * $size <= (int) config('repository.backup_max_bytes');
        } catch (\Throwable) {
            return false;
        }
    }

    private function recent(string $key): bool
    {
        try {
            $timestamp = Cache::get($key);
            $now = time();

            return is_int($timestamp) && $timestamp <= $now && $timestamp >= $now - 300;
        } catch (\Throwable) {
            return false;
        }
    }
}
