<?php

use App\Actions\BackupStore;
use App\Actions\StockEvaluator;
use App\Actions\TextBee;
use App\Models\BackupRun;
use App\Models\User;
use App\Support\RepositoryConfiguration;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('sms:check', function (TextBee $gateway): int {
    if (! $gateway->configured()) {
        $this->error('Check APP_ENV=local, TEXTBEE_ENABLED=true, API key, device ID, staff email and +639 number.');

        return 1;
    }
    $user = User::where('email', config('services.textbee.email'))->first();
    if (! $user || ! $gateway->enabledFor($user)) {
        $this->error('The configured staff account needs active inventory access.');

        return 1;
    }
    $this->info('Local settings and account checked. TextBee credentials and number ownership are unverified. No SMS sent.');

    return 0;
})->purpose('Check local SMS configuration without contacting TextBee');

Artisan::command('stock:evaluate', function (): int {
    try {
        app(StockEvaluator::class)->evaluate();
    } catch (Throwable) {
        Cache::forget('repository.stock_reconciled_at');
        $this->error('Stock reconciliation failed. Check database availability and run stock:evaluate again.');

        return 1;
    }
    Cache::put('repository.stock_reconciled_at', time(), 600);
    $this->info('Stock conditions reconciled.');

    return 0;
})->purpose('Reconcile configured stock alerts, including time-driven expiry');

Artisan::command('repository:scheduler-heartbeat', function (): void {
    Cache::put('repository.scheduler_heartbeat', time(), 600);
})->purpose('Record a private scheduler heartbeat');
Schedule::command('repository:scheduler-heartbeat')->everyMinute()->withoutOverlapping();

Schedule::command('stock:evaluate')->everyMinute()->withoutOverlapping();

Artisan::command('repository:backup', function (): int {
    try {
        $run = app(BackupStore::class)->create(null, (string) Str::uuid(), 'Scheduled technical snapshot', (string) Str::uuid());
        $this->info('Encrypted snapshot completed: '.$run->id);

        return 0;
    } catch (Throwable $exception) {
        $this->error('Backup failed. Check configuration, adapter support and private run status.');

        return 1;
    }
})->purpose('Create an encrypted local SQLite snapshot');

Artisan::command('repository:restore-copy {backup}', function (): int {
    try {
        $result = app(BackupStore::class)->restoreCopy(BackupRun::findOrFail($this->argument('backup')), null, (string) Str::uuid());
        $this->info('Verified isolated copy: '.$result['copy_id']);

        return 0;
    } catch (Throwable $exception) {
        $this->error('Recovery verification failed. The running database was not replaced.');

        return 1;
    }
})->purpose('Restore and verify a new isolated copy without replacing the running database');

$backupAt = RepositoryConfiguration::backupTime();
if ($backupAt !== null) {
    Schedule::command('repository:backup')->dailyAt($backupAt)->timezone('Asia/Manila')->withoutOverlapping();
}
