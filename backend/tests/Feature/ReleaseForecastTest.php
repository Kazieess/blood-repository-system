<?php

namespace Tests\Feature;

use App\Models\BloodUnit;
use App\Models\InventoryEvent;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReleaseForecastTest extends TestCase
{
    use RefreshDatabase;

    public function test_forecast_requires_report_access_and_verified_history(): void
    {
        config(['forecast.complete_from' => null]);
        $this->getJson('/api/v1/forecasts/releases')->assertUnauthorized();
        $this->actingAs($this->staff('Barangay Health Coordinator'))->getJson('/api/v1/forecasts/releases')->assertForbidden();
        $this->actingAs($this->staff('Report Viewer'))->getJson('/api/v1/forecasts/releases')
            ->assertOk()->assertJsonPath('data.status', 'insufficient_data')->assertJsonMissingPath('data.forecast');
    }

    public function test_unverified_scope_shows_only_matching_completed_day_activity(): void
    {
        $today = CarbonImmutable::today('Asia/Manila');
        $actor = $this->staff('Red Cross Administrator');
        config(['forecast.blood_type' => 'O+', 'forecast.component' => 'Test component',
            'forecast.location' => 'Test location', 'forecast.complete_from' => null, 'forecast.complete_through' => null]);
        $this->event($actor, $today->subDay(), 'release');
        $this->event($actor, $today->subDay()->addHour(), 'release');
        $this->event($actor, $today->subDays(8), 'release');
        $this->event($actor, $today, 'release');
        $this->event($actor, $today->subDays(2), 'release', 'Another bank');
        $this->actingAs($actor)->getJson('/api/v1/forecasts/releases')->assertOk()
            ->assertJsonPath('data.activity.units', 3)->assertJsonPath('data.activity.release_days', 2)
            ->assertJsonPath('data.activity.last_seven_days', 2)
            ->assertJsonPath('data.status', 'insufficient_data')->assertJsonMissingPath('data.forecast')->assertDontSee('API-PRIVATE');
    }

    public function test_offline_training_selects_weekday_pattern_and_exposes_only_current_aggregate_results(): void
    {
        $today = CarbonImmutable::parse('2026-12-02', 'Asia/Manila');
        $this->travelTo($today->addHours(8)->utc());
        $start = $today->subDays(84);
        config([
            'forecast.blood_type' => 'O+',
            'forecast.component' => 'Test component',
            'forecast.location' => 'Test location',
            'forecast.complete_from' => $start->toDateString(),
            'forecast.complete_through' => $today->subDay()->toDateString(),
        ]);
        $actor = $this->staff('Red Cross Administrator');
        $storage = storage_path('framework/testing/forecast-'.Str::uuid());
        $originalStorage = storage_path();
        $this->app->useStoragePath($storage);
        try {
            $this->actingAs($actor)->getJson('/api/v1/forecasts/releases')->assertOk()->assertJsonPath('data.status', 'unavailable');
            foreach (range(0, 11) as $week) {
                $day = $start->addWeeks($week);
                $this->event($actor, $day, 'release');
                $this->event($actor, $day, 'release');
            }
            $this->event($actor, $today->subDay(), 'discard');
            $this->event($actor, $today, 'release');
            $this->event($actor, $today->subDay(), 'release', 'Other location');

            $this->artisan('forecast:releases')->assertSuccessful();
            $response = $this->getJson('/api/v1/forecasts/releases')->assertOk()
                ->assertJsonPath('data.status', 'ready')->assertJsonCount(7, 'data.forecast')
                ->assertJsonPath('data.forecast.0.date', '2026-12-02')
                ->assertJsonPath('data.cutoff_date', '2026-12-01')
                ->assertJsonPath('data.evaluation.selected_method', 'ridge')
                ->assertJsonPath('data.history.0.units', 2)
                ->assertJsonPath('data.history.27.units', 0);
            $this->assertLessThan($response->json('data.evaluation.baseline_mae'), $response->json('data.evaluation.model_mae'));
            $this->assertStringNotContainsString('Private test reason', $response->getContent());
            $this->assertStringNotContainsString('API-PRIVATE-', $response->getContent());

            $path = storage_path('app/private/forecasts/releases.json');
            $original = File::get($path);
            foreach (['history.1.date' => $response->json('data.history.0.date'), 'forecast.0.units' => '1.45',
                'evaluation.selected_method' => 'baseline'] as $field => $value) {
                $artifact = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
                data_set($artifact, $field, $value);
                File::put($path, json_encode($artifact, JSON_THROW_ON_ERROR));
                $this->getJson('/api/v1/forecasts/releases')->assertOk()
                    ->assertJsonPath('data.status', 'unavailable')->assertJsonMissingPath('data.forecast');
            }
            File::put($path, $original);
            $this->travelTo($today->addDay()->utc());
            $this->getJson('/api/v1/forecasts/releases')->assertOk()->assertJsonPath('data.status', 'stale')->assertJsonMissingPath('data.forecast');
        } finally {
            $this->app->useStoragePath($originalStorage);
            File::deleteDirectory($storage);
        }
    }

    private function staff(string $name): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $name])->id, 'active' => true]);
    }

    private function event(User $actor, CarbonImmutable $date, string $action, string $location = 'Test location'): void
    {
        $unit = BloodUnit::create([
            'reference' => 'API-PRIVATE-'.Str::uuid(),
            'blood_type' => 'O+',
            'component' => 'Test component',
            'location' => $location,
            'collected_at' => $date->subDay()->utc(),
            'expires_at' => $date->addDay()->utc(),
            'created_by' => $actor->id,
            'creation_key' => (string) Str::uuid(),
            'creation_hash' => str_repeat('a', 64),
        ]);
        InventoryEvent::create([
            'blood_unit_id' => $unit->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'reason' => 'Private test reason',
            'created_at' => $date->utc()->toDateTimeString(),
        ]);
    }
}
