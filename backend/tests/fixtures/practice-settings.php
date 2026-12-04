<?php

use App\Actions\ReleaseForecast;
use App\Actions\StockEvaluator;
use App\Models\BloodUnit;
use App\Models\ClinicalField;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\InventoryEvent;
use App\Models\Role;
use App\Models\StockAlert;
use App\Models\StockRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, 'Practice setup failed: '.get_class($exception).PHP_EOL);
    exit(1);
});
$db = realpath((string) config('database.connections.sqlite.database'));
if (! $app->environment('local') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')
    || ! $db || basename($db) !== 'practice.sqlite' || filesize($db) !== 0
    || dirname(dirname($db)) !== realpath(sys_get_temp_dir()) || ! str_starts_with(basename(dirname($db)), 'repository-rehearsal-')
    || realpath(storage_path()) !== realpath(dirname($db).'/storage') || config('mail.default') !== 'array') {
    throw new RuntimeException('Use npm run practice:settings to create an isolated practice workspace.');
}
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Practice database setup failed.');
}
$password = getenv('PRACTICE_CHECK_PASSWORD') ?: Str::random(48);
if (($argv[1] ?? '') !== 'check') {
    $io = new SymfonyStyle(new ArgvInput, new ConsoleOutput);
    $password = $io->askHidden('Choose a practice password (12+ characters with mixed case, a digit and a symbol)');
    $confirmation = $io->askHidden('Confirm practice password');
    Validator::make(['password' => $password, 'password_confirmation' => $confirmation], ['password' => ['required', 'confirmed', 'max:128', Password::min(12)->mixedCase()->numbers()->symbols()]])->validate();
}
DB::transaction(function () use ($password): void {
    $role = Role::firstOrCreate(['name' => 'Red Cross Administrator']);
    $staff = User::create(['role_id' => $role->id, 'name' => 'Practice operator', 'email' => 'practice@example.test', 'password' => $password, 'active' => true]);
    $scope = ['blood_type' => config('forecast.blood_type'), 'component' => config('forecast.component'), 'location' => config('forecast.location')];
    StockRule::create([...$scope, 'threshold' => 2, 'active' => true, 'recipient_ids' => [$staff->id], 'version' => 1]);
    ClinicalField::create(['key' => 'practice_reference', 'label' => 'Practice worksheet reference', 'format' => 'text', 'required' => false, 'active' => true]);
    $donor = Donor::create(['name' => 'Practice donor', 'municipality' => 'Practice area', 'blood_type' => $scope['blood_type'], 'created_by' => $staff->id, 'updated_by' => $staff->id, 'creation_key' => Str::uuid(), 'creation_hash' => str_repeat('a', 64)]);
    $donor->assignments()->where('user_id', $staff->id)->firstOrFail()->update(['clinical_permissions' => ['laboratory.read', 'laboratory.write']]);
    $start = CarbonImmutable::parse(config('forecast.complete_from'), 'Asia/Manila');
    for ($week = 0; $week < 12; $week++) {
        $day = $start->addWeeks($week);
        $donation = Donation::create(['donor_id' => $donor->id, 'reference' => 'PRACTICE-D-'.$week, 'donated_on' => $day->toDateString(), 'location' => $scope['location'], 'status' => 'completed', 'created_by' => $staff->id, 'creation_key' => Str::uuid(), 'creation_hash' => str_repeat('b', 64)]);
        $unit = BloodUnit::create([...$scope, 'reference' => 'PRACTICE-U-'.$week, 'donation_id' => $donation->id, 'status' => 'released', 'collected_at' => $day->utc(), 'verified_at' => $day->addHour()->utc(), 'expires_at' => $day->addDay()->utc(), 'created_by' => $staff->id, 'creation_key' => Str::uuid(), 'creation_hash' => str_repeat('c', 64)]);
        InventoryEvent::create(['blood_unit_id' => $unit->id, 'actor_id' => $staff->id, 'action' => 'release', 'reason' => 'Synthetic release for software testing', 'created_at' => $day->addHours(2)->utc()]);
    }
    app(StockEvaluator::class)->evaluate();
});
$forecast = app(ReleaseForecast::class);
$forecast->generate();
if ($forecast->current()['status'] !== 'ready' || ! StockAlert::where('open', true)->where('condition', 'out_of_stock')->exists() || ! ClinicalField::where('active', true)->exists()) {
    throw new RuntimeException('Practice configuration verification failed.');
}
echo "Practice stock alert, laboratory catalog and synthetic release forecast verified.\n";
