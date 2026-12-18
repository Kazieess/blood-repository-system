<?php

namespace Tests\Feature;

use App\Actions\BackupStore;
use App\Models\BackupRun;
use App\Models\Donor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('sqlite-only')]
class BackupRecoveryTest extends TestCase
{
    use DatabaseMigrations;

    private array $ownedArtifacts = [];

    protected function tearDown(): void
    {
        foreach ($this->ownedArtifacts as $path) {
            if (File::exists($path)) {
                File::delete($path);
            }
        }
        parent::tearDown();
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role])->id, 'active' => true]);
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    public function test_actual_encrypted_snapshot_restores_to_an_isolated_copy_with_matching_records(): void
    {
        $operator = $this->staff('Red Cross Administrator');
        $donor = Donor::factory()->create(['created_by' => $operator->id, 'updated_by' => $operator->id, 'name' => 'Fictional recovery donor']);
        $this->signIn($operator);
        $donor->assignments()->where('user_id', $operator->id)->update(['clinical_permissions' => json_encode(['screening.read', 'screening.write'])]);
        $this->postJson('/api/v1/donors/'.$donor->id.'/clinical/screening', ['source_reference' => 'QA-RECOVERY-SOURCE', 'observed_at' => now()->subMinute()->toISOString(), 'payload' => ['decision' => 'recorded', 'notes' => 'Fictional recovered clinical note']], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $admin = $this->staff('System Administrator');
        $this->signIn($admin);
        $key = (string) Str::uuid();
        $headers = ['Idempotency-Key' => $key];
        $body = ['reason' => 'Fictional recovery rehearsal'];
        $this->postJson('/api/v1/backups', $body, $headers)->assertOk()->assertJsonPath('data.status', 'completed');
        $run = BackupRun::findOrFail($key);
        $artifact = app(BackupStore::class)->artifact($run);
        $this->ownedArtifacts[] = $artifact;
        $this->assertStringNotContainsString('Fictional recovery donor', File::get($artifact));
        $this->postJson('/api/v1/backups', $body, $headers)->assertOk()->assertJsonPath('data.id', $key);
        $this->assertDatabaseCount('backup_runs', 1);
        $this->postJson('/api/v1/backups/'.$key.'/restore-copy', [])->assertUnprocessable();
        $copy = $this->postJson('/api/v1/backups/'.$key.'/restore-copy', ['isolated_copy_confirmed' => true])->assertOk()->assertJsonPath('data.integrity', 'ok')->assertJsonPath('data.counts_match', true)->json('data.copy_id');
        $target = storage_path('app/private/repository-restores/'.$copy.'.sqlite');
        $this->ownedArtifacts[] = $target;
        $pdo = new PDO('sqlite:'.$target);
        $this->assertSame('Fictional recovery donor', $pdo->query('SELECT name FROM donors')->fetchColumn());
        $this->assertTrue(Hash::check('password', $pdo->query('SELECT password FROM users ORDER BY id LIMIT 1')->fetchColumn()));
        $recoveredClinical = json_decode(Crypt::decryptString($pdo->query('SELECT payload FROM clinical_entries')->fetchColumn()), true);
        $this->assertSame('Fictional recovered clinical note', $recoveredClinical['notes']);
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM donor_assignments WHERE active = 1')->fetchColumn());
        $pdo = null;
        $this->assertDatabaseHas('donors', ['id' => $donor->id]);
        $this->getJson('/api/v1/backups')->assertOk()->assertJsonMissingPath('data.0.checksum')->assertJsonMissingPath('data.0.payload');
        $this->get('/storage/repository-backups/'.$key.'.enc')->assertForbidden();
    }

    public function test_tampered_artifacts_are_rejected_without_a_verified_restore(): void
    {
        $admin = $this->staff('System Administrator');
        $this->signIn($admin);
        $key = (string) Str::uuid();
        $this->postJson('/api/v1/backups', ['reason' => 'Fictional tamper check'], ['Idempotency-Key' => $key])->assertOk();
        $run = BackupRun::findOrFail($key);
        $artifact = app(BackupStore::class)->artifact($run);
        $this->ownedArtifacts[] = $artifact;
        $bytes = File::get($artifact);
        $run->update(['bytes' => strlen($bytes) + 1]);
        $this->postJson('/api/v1/backups/'.$key.'/restore-copy', ['isolated_copy_confirmed' => true])
            ->assertStatus(500)->assertJsonMissingPath('trace');
        $this->assertNull($run->fresh()->verified_at);
        $run->update(['bytes' => strlen($bytes)]);
        $bytes[0] = $bytes[0] === 'A' ? 'B' : 'A';
        File::put($artifact, $bytes);
        $this->postJson('/api/v1/backups', ['reason' => 'Fictional tamper check'], ['Idempotency-Key' => $key])->assertConflict();
        $this->postJson('/api/v1/backups/'.$key.'/restore-copy', ['isolated_copy_confirmed' => true])->assertStatus(500)->assertJsonMissingPath('trace');
        $this->assertDatabaseHas('backup_runs', ['id' => $key, 'verified_at' => null, 'restore_copy' => null]);
        File::delete($artifact);
        $this->postJson('/api/v1/backups', ['reason' => 'Fictional tamper check'], ['Idempotency-Key' => $key])->assertConflict();
    }

    public function test_readiness_warns_when_the_scheduled_snapshot_exceeds_capacity(): void
    {
        config(['repository.backup_at' => '18:00', 'repository.backup_max_bytes' => 1]);
        $this->artisan('repository:deployment-check', ['--local' => true])
            ->expectsOutputToContain('SQLite database fits configured snapshot capacity')
            ->assertFailed();
    }

    public function test_permissions_and_unsupported_adapter_are_explicit(): void
    {
        $this->signIn($this->staff('Red Cross Administrator'));
        $this->getJson('/api/v1/backups')->assertForbidden();
        $this->postJson('/api/v1/backups', ['reason' => 'Fictional scope test'], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
        $this->signIn($this->staff('System Administrator'));
        $this->getJson('/api/v1/donors')->assertForbidden();
        $this->postJson('/api/v1/backups', ['reason' => 'Missing retry reference'])->assertUnprocessable();
        $this->getJson('/api/v1/backups')->assertOk()->assertJsonPath('supported', true)->assertJsonPath('schedule_pht', null);
        config(['repository.backup_at' => '25:00']);
        $this->getJson('/api/v1/backups')->assertOk()->assertJsonPath('schedule_pht', null);
        config(['repository.backup_at' => '23:59']);
        $this->getJson('/api/v1/backups')->assertOk()->assertJsonPath('schedule_pht', '23:59');
        $admin = auth('web')->user()->load('role');
        config(['database.default' => 'mysql']);
        try {
            $this->postJson('/api/v1/backups', ['reason' => 'Unsupported adapter test'], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable();
        } finally {
            config(['database.default' => 'sqlite']);
        }

    }
}
