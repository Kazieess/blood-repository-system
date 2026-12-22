<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\AvailabilitySnapshot;
use App\Models\BloodUnit;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role = 'Red Cross Administrator'): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role])->id, 'active' => true]);
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function stock(User $user, string $status = 'available', string $location = 'Fictional store'): BloodUnit
    {
        $donor = Donor::factory()->create(['created_by' => $user->id, 'updated_by' => $user->id]);
        $source = Donation::create(['donor_id' => $donor->id, 'reference' => 'QA-'.Str::uuid(), 'donated_on' => now('Asia/Manila')->subDay()->toDateString(), 'location' => $location, 'status' => 'completed', 'created_by' => $user->id, 'creation_key' => (string) Str::uuid(), 'creation_hash' => str_repeat('b', 64), 'version' => 1]);

        return BloodUnit::create(['reference' => 'QA-'.Str::uuid(), 'donation_id' => $source->id, 'blood_type' => 'O+', 'component' => '=Fictional component', 'location' => $location, 'collected_at' => now()->subDay(), 'expires_at' => now()->addHour(), 'status' => $status, 'verified_at' => $status === 'available' ? now() : null, 'created_by' => $user->id, 'creation_key' => (string) Str::uuid(), 'creation_hash' => str_repeat('c', 64), 'version' => 1]);
    }

    public function test_filtered_quantity_covers_every_page_and_excludes_other_locations(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        foreach (range(1, 26) as $number) {
            $this->stock($admin)->update(['component' => 'Component '.$number]);
        }
        $this->stock($admin)->update(['component' => 'Component 1']);
        $this->stock($admin, 'pending', 'Another store');
        $url = '/api/v1/reports/inventory?location=Fictional%20store';
        $this->getJson($url)->assertOk()->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.total', 26)->assertJsonPath('meta.filtered_quantity', 27);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.from', 26)->assertJsonPath('meta.filtered_quantity', 27);
        $this->getJson('/api/v1/reports/expiry?location=Missing')->assertOk()->assertJsonPath('meta.filtered_quantity', 0);
    }

    public function test_large_inventory_stays_paginated_and_enforces_the_export_limit_by_group(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $row = ['blood_type' => 'O+', 'location' => 'QA store', 'created_by' => $admin->id,
            'collected_at' => now()->subDay(), 'expires_at' => now()->addDay(), 'creation_hash' => str_repeat('a', 64)];
        foreach (array_chunk(range(1, 5001), 75) as $batch) {
            BloodUnit::insert(array_map(fn ($i) => [...$row, 'id' => (string) Str::uuid(),
                'creation_key' => (string) Str::uuid(), 'component' => 'Group '.$i, 'reference' => 'QA-'.$i], $batch));
        }
        $this->getJson('/api/v1/inventory?per_page=50&page=101')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 5001)->assertJsonPath('available_total', 0);
        $path = '/api/v1/reports/inventory';
        $this->getJson($path.'?page=201')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 5001)->assertJsonPath('meta.export_limit', 5000);
        $this->postJson($path.'/export')->assertUnprocessable()->assertJsonMissingPath('csv');
        BloodUnit::where('reference', 'QA-5001')->update(['component' => 'Group 1']);
        $this->getJson($path)->assertOk()->assertJsonPath('meta.total', 5000)->assertJsonPath('meta.filtered_quantity', 5001);
        $this->postJson($path.'/export')->assertOk()->assertJsonPath('row_count', 5000);
    }

    public function test_reports_reconcile_filter_and_export_without_private_fields(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin);
        $this->stock($admin);
        $this->stock($admin, 'pending');
        $this->stock($admin, 'spoiled', 'Other location');
        $this->getJson('/api/v1/reports/inventory?location=0')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/reports/donations?location=0')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/reports/donations?blood_type=O%2B')->assertUnprocessable();
        $this->postJson('/api/v1/reports/donations/export?blood_type=O%2B')->assertUnprocessable();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'report.donations.exported']);
        $this->getJson('/api/v1/reports/inventory?location=Fictional%20store')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.units', 2)->assertJsonMissingPath('data.0.reference');
        $csv = $this->postJson('/api/v1/reports/inventory/export?location=Fictional%20store')->assertOk()->json('csv');
        $this->assertStringContainsString("'=Fictional component", $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.inventory.exported']);
        $this->getJson('/api/v1/reports/inventory?from=2099-01-01')->assertOk()->assertJsonPath('meta.total', 0);
        $viewer = $this->staff('Report Viewer');
        $this->signIn($viewer);
        $this->getJson('/api/v1/reports/expiry')->assertOk();
        $this->getJson('/api/v1/reports/donations')->assertForbidden();
        $this->getJson('/api/v1/inventory')->assertForbidden();
        $worker = $this->staff('Red Cross Personnel');
        $this->signIn($worker);
        $this->getJson('/api/v1/reports/donations')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('meta.filtered_quantity', 0);
        $this->signIn($admin);
        $this->getJson('/api/v1/reports/donations')->assertOk()->assertJsonPath('data.0.units', 4);
    }

    public function test_public_snapshot_requires_explicit_publication_and_expires_or_withdraws(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $unit = $this->stock($admin);
        $this->stock($admin, 'spoiled');
        $this->stock($admin, 'pending');
        $this->freezeTime();
        $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonPath('state', 'unavailable')
            ->assertJsonPath('checked_at', now()->toISOString());
        $body = ['location' => 'Fictional store', 'public_label' => 'QA Public Center', 'valid_minutes' => 120, 'confirmed' => true, 'reason' => 'Publish fictional totals'];
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $id = $this->postJson('/api/v1/publications', $body, $key)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/publications', [...$body, 'valid_minutes' => '120', 'confirmed' => '1'], $key)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/publications', [...$body, 'public_label' => 'Changed'], $key)->assertConflict();
        $this->assertDatabaseCount('availability_snapshots', 1);
        $response = $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonPath('state', 'available')->assertJsonPath('data.0.units', 1)->assertJsonPath('data.0.location', 'QA Public Center');
        $this->assertEqualsCanonicalizing(['blood_type', 'component', 'location', 'units'], array_keys($response->json('data.0')));
        $this->assertStringNotContainsString($unit->reference, $response->getContent());
        $this->travel(61)->minutes();
        $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonPath('state', 'stale')->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/publications/'.$id.'/withdraw', ['reason' => 'Withdraw fictional snapshot'])->assertOk();
        $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonPath('state', 'unavailable');
    }

    public function test_banks_are_published_together_with_distinct_labels_and_counts_only(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin);
        $second = $this->stock($admin, 'available', 'Internal B');
        $this->stock($admin, 'available', 'Internal B');
        $this->stock($admin, 'quarantined', 'Internal B');
        $this->stock($admin, 'pending', 'Internal C');
        $this->stock($admin, 'available', 'Private D');
        $body = ['location' => 'Fictional store', 'public_label' => 'Bank A', 'valid_minutes' => 10,
            'additional_banks' => [['location' => 'Internal B', 'public_label' => 'Bank B'], ['location' => 'Internal C', 'public_label' => 'Bank C']],
            'confirmed' => true, 'reason' => 'QA multi-bank'];
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson('/api/v1/publications', [...$body, 'public_label' => 'bank b'], $key)->assertUnprocessable();
        $this->postJson('/api/v1/publications', [...$body, 'location' => 'Internal B'], $key)->assertUnprocessable();
        $this->postJson('/api/v1/publications', $body, $key)->assertCreated();
        $result = $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('facility_contact.banks', ['Bank A', 'Bank B', 'Bank C'])
            ->assertDontSee($second->reference)->assertDontSee('Internal B')->assertDontSee('Private D');
        $this->assertEquals(['Bank A' => 1, 'Bank B' => 2], array_column($result->json('data'), 'units', 'location'));
    }

    public function test_history_uses_server_time_and_never_reactivates_an_older_publication(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin);
        $this->freezeSecond();
        $body = ['location' => 'Fictional store', 'public_label' => 'QA Center', 'confirmed' => true, 'reason' => 'QA totals'];
        $ids = [];
        foreach ([30, 5] as $minutes) {
            $ids[] = $this->postJson('/api/v1/publications', [...$body, 'valid_minutes' => $minutes],
                ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        }
        [$older, $id] = $ids;
        $this->postJson('/api/v1/publications/'.$older.'/withdraw', ['reason' => 'Old dialog'])->assertConflict();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'availability.withdrawn']);
        $this->assertNull(AvailabilitySnapshot::findOrFail($older)->withdrawn_at);
        $this->getJson('/api/v1/publications')->assertOk()->assertJsonPath('checked_at', now()->toISOString())
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.state', 'available')
            ->assertJsonPath('data.1.state', 'superseded');
        $this->travel(5)->minutes();
        $this->getJson('/api/v1/publications')->assertJsonPath('data.0.state', 'stale');
        $this->getJson('/api/v1/public/availability')->assertJsonPath('state', 'stale')->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/publications/'.$id.'/withdraw', ['reason' => 'QA withdrawal'])->assertOk();
        $this->getJson('/api/v1/publications')->assertJsonPath('data.0.state', 'withdrawn')
            ->assertJsonPath('data.1.state', 'superseded');
        $this->getJson('/api/v1/public/availability')->assertJsonPath('state', 'unavailable')->assertJsonCount(0, 'data');
    }

    public function test_optional_public_contact_follows_publication_approval_and_expiry(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin, 'pending');
        $body = ['location' => 'Fictional store', 'public_label' => 'QA facility', 'public_phone' => '+1 (202) 555-0100',
            'public_hours' => 'Mon-Fri 09:00-16:00', 'valid_minutes' => 10, 'confirmed' => true, 'reason' => 'QA contact'];
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson('/api/v1/publications', [...$body, 'public_phone' => 'staff@example.test'], $key)->assertUnprocessable();
        $this->postJson('/api/v1/publications', [...$body, 'confirmed' => false], $key)->assertUnprocessable();
        $this->postJson('/api/v1/publications', $body, $key)->assertCreated();
        $this->postJson('/api/v1/publications', [...$body, 'public_hours' => 'Saturday'], $key)->assertConflict();
        $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('facility_contact.label', 'QA facility')->assertJsonPath('facility_contact.phone', $body['public_phone'])
            ->assertJsonPath('facility_contact.hours', $body['public_hours']);
        $this->travel(11)->minutes();
        $this->getJson('/api/v1/public/availability')->assertJsonPath('facility_contact', null);
    }

    public function test_stock_change_invalidates_publication_and_denied_staff_cannot_publish(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $unit = $this->stock($admin);
        $body = ['location' => 'Fictional store', 'public_label' => 'QA Center', 'valid_minutes' => 30, 'confirmed' => true, 'reason' => 'Fictional publication'];
        $this->postJson('/api/v1/publications', $body, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->postJson('/api/v1/inventory/'.$unit->id.'/transitions', ['version' => 1, 'action' => 'release', 'reason' => 'Fictional release'])->assertOk();
        $this->getJson('/api/v1/public/availability')->assertOk()->assertJsonPath('state', 'stale');
        $this->signIn($this->staff('Report Viewer'));
        $this->postJson('/api/v1/publications', $body, ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
        $this->getJson('/api/v1/publications')->assertForbidden();
    }

    public function test_publication_and_export_fail_closed_when_audit_fails(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin);
        AuditLog::creating(function () {
            throw new \RuntimeException('Fictional audit outage');
        });
        try {
            $this->postJson('/api/v1/publications', ['location' => 'Fictional store', 'public_label' => 'QA Center', 'valid_minutes' => 30, 'confirmed' => true, 'reason' => 'Fictional publication'], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(500);
            $this->postJson('/api/v1/reports/inventory/export')->assertStatus(500);
        } finally {
            AuditLog::flushEventListeners();
        }
        $this->assertDatabaseCount('availability_snapshots', 0);
    }

    public function test_reports_do_not_count_unusable_sources_as_available(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin);
        $this->stock($admin)->update(['donation_id' => null]);
        $this->stock($admin)->update(['verified_at' => null]);
        $this->stock($admin)->donation->update(['status' => 'voided']);
        foreach (['inventory', 'expiry'] as $kind) {
            $rows = $this->getJson('/api/v1/reports/'.$kind)->assertOk()->json('data');
            $this->assertSame(['available' => 1, 'unverified' => 3], collect($rows)->pluck('units', 'stock_state')->all());
        }
        $this->assertSame(1, BloodUnit::available()->count());
        $inventory = $this->getJson('/api/v1/inventory')->assertOk()->assertJsonPath('available_total', 1)->json('data');
        $states = collect($inventory)->countBy('stock_state');
        $this->assertSame(1, $states->get('available'));
        $this->assertSame(3, $states->get('unverified'));
        foreach ($inventory as $unit) {
            $this->getJson('/api/v1/inventory/'.$unit['id'])->assertOk()
                ->assertJsonPath('data.stock_state', $unit['stock_state'])
                ->assertJsonMissingPath('data.donation_id');
        }
    }

    public function test_publication_recovers_from_real_duplicate_key_after_a_stale_lookup(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->stock($admin);
        $body = ['location' => 'Fictional store', 'public_label' => 'QA Center', 'valid_minutes' => 30, 'confirmed' => true, 'reason' => 'Fictional publication'];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $id = $this->postJson('/api/v1/publications', $body, $headers)->assertCreated()->json('data.id');
        $originalScopes = AvailabilitySnapshot::getAllGlobalScopes();
        foreach ([false, true] as $changed) {
            $firstRead = true;
            // Force the initial lookup to miss a committed winner; the insert still uses the real unique constraint.
            AvailabilitySnapshot::addGlobalScope('stale-read', function (Builder $query) use (&$firstRead): void {
                if ($firstRead) {
                    $firstRead = false;
                    $query->whereRaw('1 = 0');
                }
            });
            try {
                $response = $this->postJson('/api/v1/publications', [...$body, 'public_label' => $changed ? 'Changed label' : 'QA Center'], $headers);
                if ($changed) {
                    $response->assertConflict();
                } else {
                    $response->assertCreated()->assertJsonPath('data.id', $id);
                }
            } finally {
                AvailabilitySnapshot::setAllGlobalScopes($originalScopes);
            }
        }
        $this->assertDatabaseCount('availability_snapshots', 1);
        $this->assertSame(1, AuditLog::where('action', 'availability.published')->count());
    }
}
