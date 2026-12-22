<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Donor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class StaffSecurityTest extends TestCase
{
    use RefreshDatabase;

    private string $password = 'Fictional-Password9!';

    private function staff(string $role = 'System Administrator'): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role])->id, 'active' => true, 'password' => $this->password])->fresh();
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh(), 'web');
        $this->withSession(['account_session_version' => $user->fresh()->session_version]);
    }

    public function test_admin_reset_checks_privileges_version_and_credentials_and_revokes_sessions(): void
    {
        $admin = $this->staff();
        $target = $this->staff('Red Cross Personnel');
        $body = ['current_password' => $this->password, 'password' => 'Replacement9!QA', 'password_confirmation' => 'Replacement9!QA', 'version' => $target->version, 'reason' => 'Verified recovery'];
        $path = '/api/v1/staff/'.$target->id.'/password';
        $this->signIn($target);
        $this->postJson($path, $body)->assertForbidden();
        $this->signIn($admin);
        $this->postJson('/api/v1/staff/'.$admin->id.'/password', $body)->assertUnprocessable();
        $this->postJson($path, [...$body, 'current_password' => 'incorrect'])->assertUnprocessable();
        $this->postJson($path, [...$body, 'version' => $target->version + 1])->assertConflict();
        $token = Password::createToken($target);
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.password_updated', true)->assertDontSee($body['password']);
        $fresh = $target->fresh();
        $this->assertTrue(Hash::check($body['password'], $fresh->password));
        $this->assertFalse(Password::tokenExists($fresh, $token));
        $this->assertSame($target->role_id, $fresh->role_id);
        $this->assertSame($target->session_version + 1, $fresh->session_version);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'subject_id' => (string) $target->id, 'action' => 'staff.password_recovered']);
    }

    public function test_staff_search_treats_wildcards_and_zero_literally(): void
    {
        $admin = $this->staff();
        $admin->update(['name' => 'Operator', 'email' => 'qa@example.test']);
        $this->signIn($admin);
        foreach (['0', '%25', '_'] as $term) {
            $this->getJson('/api/v1/staff?q='.$term)->assertOk()->assertJsonPath('meta.total', 0);
        }
        $this->getJson('/api/v1/staff?q=Operator')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_account_forms_reject_non_text_fields_without_changing_accounts(): void
    {
        $invalid = ['unexpected'];
        $this->postJson('/api/v1/auth/login', ['email' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('email');
        $admin = $this->staff();
        $this->signIn($admin);
        $this->postJson('/api/v1/staff', ['email' => $invalid, 'current_password' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'current_password']);
        $this->patchJson('/api/v1/staff/'.$admin->id, ['current_password' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson('/api/v1/auth/password', ['current_password' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_account_creation_is_reauthenticated_retry_safe_and_private(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $body = ['name' => 'QA Worker', 'email' => 'qa.worker@example.test', 'role' => 'Red Cross Personnel', 'password' => $this->password, 'password_confirmation' => $this->password, 'current_password' => $this->password, 'reason' => 'Fictional provisioning'];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson('/api/v1/staff', [...$body, 'current_password' => 'wrong'], $headers)->assertUnprocessable();
        $id = $this->postJson('/api/v1/staff', $body, $headers)->assertCreated()->assertJsonPath('data.version', 1)->assertJsonMissingPath('data.password')->json('data.id');
        $this->postJson('/api/v1/staff', $body, $headers)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/staff', [...$body, 'name' => 'Changed'], $headers)->assertConflict();
        $this->assertSame(2, User::count());
        $this->assertTrue(Hash::check($this->password, User::findOrFail($id)->password));
        $this->assertStringNotContainsString($this->password, AuditLog::all()->toJson());
        $this->getJson('/api/v1/staff')->assertOk()->assertJsonMissingPath('data.0.provisioning_hash');
        $this->signIn($this->staff('Red Cross Administrator'));
        $this->getJson('/api/v1/staff')->assertForbidden();
    }

    public function test_access_changes_revoke_assignments_and_prior_sessions_without_self_lockout(): void
    {
        $admin = $this->staff();
        $worker = $this->staff('Red Cross Personnel');
        $donor = Donor::factory()->create(['created_by' => $worker->id, 'updated_by' => $worker->id]);
        $this->signIn($admin);
        $body = ['name' => $worker->name, 'role' => 'Report Viewer', 'active' => true, 'version' => 1, 'current_password' => $this->password, 'reason' => 'Change fictional responsibilities'];
        $this->patchJson('/api/v1/staff/'.$worker->id, $body)->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson('/api/v1/staff/'.$worker->id, $body)->assertConflict();
        $this->assertDatabaseHas('donor_assignments', ['donor_id' => $donor->id, 'user_id' => $worker->id, 'active' => false]);
        $this->patchJson('/api/v1/staff/'.$admin->id, [...$body, 'role' => 'System Administrator', 'active' => false])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->actingAs($worker->fresh(), 'web')->withSession(['account_session_version' => 1]);
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->signIn($worker);
        $this->getJson('/api/v1/reports/inventory')->assertOk();
    }

    public function test_supervised_recovery_updates_existing_account_and_invalidates_credentials(): void
    {
        $admin = $this->staff();
        $worker = $this->staff('Red Cross Personnel');
        $token = Password::createToken($worker);
        $this->artisan('app:recover-staff-password')
            ->expectsQuestion('System Administrator email', $admin->email)
            ->expectsQuestion('Administrator password', $this->password)
            ->expectsQuestion('Verified staff account email', $worker->email)
            ->expectsQuestion('New staff password', 'Recovered-Fictional8!')
            ->expectsQuestion('Confirm new staff password', 'Recovered-Fictional8!')
            ->assertSuccessful();
        $worker->refresh();
        $this->assertTrue(Hash::check('Recovered-Fictional8!', $worker->password));
        $this->assertFalse(Password::tokenExists($worker, $token));
        $this->assertSame(2, $worker->session_version);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.password_recovered', 'actor_id' => $admin->id, 'subject_id' => (string) $worker->id]);
    }

    public function test_supervised_recovery_requires_administrator_credentials(): void
    {
        foreach ([[$this->staff(), 'incorrect'], [$this->staff('Red Cross Personnel'), $this->password]] as [$actor, $password]) {
            $this->artisan('app:recover-staff-password')
                ->expectsQuestion('System Administrator email', $actor->email)
                ->expectsQuestion('Administrator password', $password)
                ->assertFailed();
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'staff.password_recovered']);
    }

    public function test_supervised_recovery_rejects_self_and_inactive_targets(): void
    {
        $admin = $this->staff();
        $inactive = $this->staff('Red Cross Personnel');
        $inactive->update(['active' => false]);
        foreach ([$admin, $inactive] as $target) {
            $this->artisan('app:recover-staff-password')
                ->expectsQuestion('System Administrator email', $admin->email)
                ->expectsQuestion('Administrator password', $this->password)
                ->expectsQuestion('Verified staff account email', $target->email)
                ->assertFailed();
            $this->assertSame(1, $target->fresh()->session_version);
        }
    }

    public function test_supervised_recovery_is_disabled_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->artisan('app:recover-staff-password')->assertFailed();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_password_reset_is_single_use_and_invalidates_sessions(): void
    {
        $user = $this->staff();
        $token = Password::createToken($user);
        $new = 'Different-Fictional9!';
        $body = ['email' => $user->email, 'token' => $token, 'password' => $new, 'password_confirmation' => $new];
        $this->postJson('/api/v1/auth/reset-password', [...$body, 'token' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/reset-password', $body)->assertOk();
        $this->assertTrue(Hash::check($new, $user->fresh()->password));
        $this->postJson('/api/v1/auth/reset-password', $body)->assertUnprocessable();
        $this->assertSame(2, $user->fresh()->session_version);
        $this->actingAs($user->fresh(), 'web')->withSession(['account_session_version' => 1]);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_production_reset_links_require_a_valid_origin_and_secure_smtp_settings(): void
    {
        config([
            'app.env' => 'production',
            'repository.password_reset_email' => true,
            'mail.from.address' => 'recovery@staff.example.test',
            'mail.default' => 'secure_test',
            'mail.mailers.secure_test' => ['transport' => 'smtp', 'host' => 'smtp.example.test', 'port' => 465, 'scheme' => 'smtps'],
            'mail.mailers.plain_test' => ['transport' => 'smtp', 'host' => 'smtp.example.test', 'port' => 587, 'require_tls' => false],
        ]);
        foreach (['https://', 'http://staff.example.test', 'https://localhost', 'https://127.0.0.1', 'https://staff.example.test/path', 'https://test@staff.example.test', 'https://staff.example.test?query=1'] as $url) {
            config(['app.url' => $url]);
            $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', false);
        }
        config(['app.url' => 'https://staff.example.test']);
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', true);
        $ses = ['transport' => 'smtp', 'host' => 'email-smtp.ap-southeast-1.amazonaws.com', 'port' => 465, 'scheme' => 'smtps'];
        config(['mail.default' => 'missing_credentials', 'mail.mailers.missing_credentials' => $ses]);
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', false);
        config(['mail.default' => 'configured_test', 'mail.mailers.configured_test' => [...$ses, 'username' => 'fictional', 'password' => 'fictional']]);
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', true);
        config(['mail.default' => 'plain_test']);
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', false);
        config(['mail.default' => 'secure_test', 'mail.from.address' => 'hello@example.com']);
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', false);
    }

    public function test_mail_outage_returns_the_same_public_message_and_logs_only_a_reference(): void
    {
        config(['repository.password_reset_email' => true, 'mail.default' => 'smtp']);
        Log::spy();
        Password::shouldReceive('sendResetLink')->once()->andThrow(new TransportException('Private test diagnostic'));
        Password::shouldReceive('sendResetLink')->once()->andReturn(Password::INVALID_USER);
        $failed = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'qa@example.test'])->assertOk();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk();
        $this->assertSame($unknown->json(), $failed->json());
        Log::shouldHaveReceived('warning')->once()->with('Recovery mail transport failed.', ['request_id' => $failed->headers->get('X-Request-ID')]);
    }

    public function test_email_recovery_is_disabled_until_configured_and_avoids_account_enumeration(): void
    {
        $user = $this->staff();
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', false);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertStatus(503);
        config(['repository.password_reset_email' => true, 'mail.default' => 'custom', 'mail.mailers.custom' => ['transport' => 'log']]);
        $this->getJson('/api/v1/auth/recovery')->assertOk()->assertJsonPath('email_recovery_enabled', false);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertStatus(503);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        Notification::fake();
        config(['repository.password_reset_email' => true, 'mail.default' => 'smtp']);
        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk()->json();
        $this->assertSame($known, $unknown);
        Notification::assertSentTo($user, ResetPassword::class);
        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_change_password_keeps_current_session_and_audit_failure_rolls_back(): void
    {
        $user = $this->staff();
        $this->signIn($user);
        $new = 'Changed-Fictional9!';
        $body = ['current_password' => $this->password, 'password' => $new, 'password_confirmation' => $new];
        AuditLog::creating(function () {
            throw new \RuntimeException('Fictional audit outage');
        });
        try {
            $this->postJson('/api/v1/auth/password', $body)->assertStatus(500);
        } finally {
            AuditLog::flushEventListeners();
        }
        $this->assertTrue(Hash::check($this->password, $user->fresh()->password));
        $this->postJson('/api/v1/auth/password', $body)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh(), 'web');
        $this->getJson('/api/v1/me')->assertOk();
    }

    public function test_staff_writes_revalidate_actor_after_authorization_was_loaded(): void
    {
        $worker = $this->staff('Red Cross Personnel');
        $viewerRole = Role::firstOrCreate(['name' => 'Report Viewer']);
        foreach ([['active' => false], ['session_version' => 2], ['role_id' => $viewerRole->id], ['password' => Hash::make('Different-Fictional9!')]] as $changed) {
            $admin = $this->staff();
            $this->signIn($admin);
            DB::table('users')->where('id', $admin->id)->update($changed);
            $status = isset($changed['role_id']) ? 403 : (isset($changed['password']) ? 422 : 401);
            $body = ['name' => 'QA Unchanged', 'role' => 'Red Cross Personnel', 'active' => true, 'version' => 1, 'current_password' => $this->password, 'reason' => 'Fictional stale authorization'];
            $this->patchJson('/api/v1/staff/'.$worker->id, $body)->assertStatus($status);
            $this->assertSame(1, $worker->fresh()->version);

            $admin = $this->staff();
            $this->signIn($admin);
            DB::table('users')->where('id', $admin->id)->update($changed);
            $this->postJson('/api/v1/staff', [...$body, 'email' => 'qa.stale@example.test', 'password' => $this->password, 'password_confirmation' => $this->password], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus($status);
            $this->assertDatabaseMissing('users', ['email' => 'qa.stale@example.test']);
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'staff.updated']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'staff.created']);
    }

    public function test_staff_update_accepts_valid_string_version_and_boolean_without_revoking_access(): void
    {
        $admin = $this->staff();
        $this->signIn($admin);
        $this->patchJson('/api/v1/staff/'.$admin->id, ['name' => 'QA Renamed Administrator', 'role' => 'System Administrator', 'active' => '1', 'version' => '1', 'current_password' => $this->password, 'reason' => 'Correct fictional display name'])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.active', true);
        $this->assertSame(1, $admin->fresh()->session_version);
    }

    public function test_password_change_rejects_revoked_session_after_authorization_was_loaded(): void
    {
        foreach ([['active' => false], ['session_version' => 2]] as $changed) {
            $user = $this->staff();
            $this->signIn($user);
            DB::table('users')->where('id', $user->id)->update($changed);
            $new = 'Changed-Fictional9!';
            $this->postJson('/api/v1/auth/password', ['current_password' => $this->password, 'password' => $new, 'password_confirmation' => $new])->assertUnauthorized();
            $this->assertTrue(Hash::check($this->password, $user->fresh()->password));
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.password_changed']);
    }
}
