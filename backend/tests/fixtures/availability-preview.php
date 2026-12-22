<?php

use App\Models\AvailabilitySnapshot;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = realpath((string) config('database.connections.sqlite.database'));
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.url') || ! $db || basename($db) !== 'fictional.sqlite'
    || dirname(dirname($db)) !== realpath(sys_get_temp_dir())
    || ! str_starts_with(basename(dirname($db)), 'repository-availability-') || filesize($db) !== 0) {
    throw new RuntimeException('Start this fixture using npm run preview:availability.');
}
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Preview migrations failed.');
}
DB::transaction(function (): void {
    $staff = User::create(['name' => 'Fictional publisher', 'email' => 'preview@example.test', 'password' => Str::random(48), 'active' => false]);
    $rows = [];
    foreach ([['O+', 'Red cells', 5], ['A+', 'Plasma', 3], ['AB-', 'Platelets', 2]] as [$type, $component, $units]) {
        $rows[] = ['blood_type' => $type, 'component' => $component, 'location' => 'Fictional QA facility', 'units' => $units];
    }
    $rows[] = ['blood_type' => 'O+', 'component' => 'Red cells', 'location' => 'Fictional second bank', 'units' => 1];
    AvailabilitySnapshot::create(['published_by' => $staff->id, 'published_at' => now(), 'valid_until' => now()->addHours(2),
        'request_hash' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), 'payload' => $rows,
        'facility_contact' => ['label' => 'Fictional QA facility', 'phone' => null, 'hours' => 'Mon-Fri 09:00-16:00 (fictional)']]);
});
