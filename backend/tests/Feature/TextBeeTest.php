<?php

namespace Tests\Feature;

use App\Actions\StockEvaluator;
use App\Models\Role;
use App\Models\StockAlert;
use App\Models\StockRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TextBeeTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = ['condition' => 'out_of_stock'];

    private const URL = 'https://api.textbee.dev/api/v1/gateway/send-sms';

    private string $path;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->staff = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Red Cross Personnel'])->id, 'active' => true]);
        StockRule::create(['blood_type' => 'O+', 'component' => 'QA component', 'location' => 'QA store', 'threshold' => 1,
            'active' => true, 'recipient_ids' => [$this->staff->id], 'version' => 1]);
        app(StockEvaluator::class)->evaluate();
        $this->path = '/api/v1/stock-alerts/'.StockAlert::sole()->id.'/sms';
        config(['app.env' => 'local', 'services.textbee' => ['enabled' => true, 'key' => 'qa-key',
            'phone' => '+639000000000', 'email' => $this->staff->email, 'device' => str_repeat('a', 24)]]);
    }

    public function test_only_one_fixed_reminder_is_queued_without_acknowledging_or_exposing_settings(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['success' => true, 'recipientCount' => 1, 'smsBatchId' => str_repeat('b', 24)]])]);
        $this->actingAs($this->staff, 'web');
        $this->artisan('sms:check')->assertSuccessful();
        $this->getJson('/api/v1/stock-alerts')->assertJsonPath('sms_enabled', true);
        Http::assertNothingSent();
        $this->postJson($this->path, self::BODY + ['recipients' => ['invalid'], 'message' => 'override'])->assertUnprocessable();
        $this->postJson($this->path, self::BODY)->assertOk()->assertExactJson(['data' => ['sms_status' => 'queued']]);
        $this->postJson($this->path, self::BODY)->assertConflict();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::URL
            && $request->hasHeader('x-api-key', 'qa-key') && Str::isUuid($request->header('Idempotency-Key')[0])
            && $request->data() === ['deviceId' => str_repeat('a', 24), 'recipients' => ['+639000000000'],
                'message' => 'Blood Repository: A stock alert needs your attention. Sign in to the staff workspace to review it.']);
        $this->getJson('/api/v1/stock-alerts')->assertJsonPath('data.0.sms_status', 'queued')
            ->assertJsonPath('unacknowledged_open_count', 1)->assertDontSee('qa-key')->assertDontSee('+639000000000');
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.sms.queued', 'actor_id' => $this->staff->id]);
    }

    public function test_rejects_unauthorized_and_unconfigured_requests(): void
    {
        Http::fake();
        $this->postJson($this->path, self::BODY)->assertUnauthorized();
        $this->actingAs($this->staff, 'web');
        config(['app.env' => 'production']);
        $this->postJson($this->path, self::BODY)->assertForbidden();
        config(['app.env' => 'local', 'services.textbee.enabled' => false]);
        $this->getJson('/api/v1/stock-alerts')->assertJsonPath('sms_enabled', false);
        $this->postJson($this->path, self::BODY)->assertForbidden();
        config(['services.textbee.enabled' => true, 'services.textbee.email' => 'another@example.test']);
        $this->postJson($this->path, self::BODY)->assertForbidden();
        config(['services.textbee.email' => $this->staff->email, 'services.textbee.phone' => 'invalid']);
        $this->artisan('sms:check')->assertFailed();
        $this->postJson($this->path, self::BODY)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_rechecks_condition_acknowledgement_and_current_assignment(): void
    {
        Http::fake();
        $this->actingAs($this->staff, 'web');
        $this->postJson($this->path, ['condition' => 'low_stock'])->assertConflict();
        $this->postJson(str_replace('/sms', '/acknowledge', $this->path), self::BODY)->assertOk();
        $this->postJson($this->path, self::BODY)->assertConflict();
        StockRule::sole()->update(['recipient_ids' => []]);
        $this->postJson($this->path, self::BODY)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_only_definite_rejections_allow_manual_retries(): void
    {
        Http::fake([self::URL => Http::sequence()->push('private response', 401)->push('', 429)->push(['data' => ['success' => true]])]);
        $this->actingAs($this->staff, 'web');
        foreach (['rejected', 'quota', 'unknown'] as $status) {
            $this->postJson($this->path, self::BODY)->assertExactJson(['data' => ['sms_status' => $status]]);
        }
        $this->postJson($this->path, self::BODY)->assertConflict();
        Http::assertSentCount(3);
    }

    public function test_timeout_blocks_resubmission_and_keeps_acknowledgement_available(): void
    {
        Http::fake([self::URL => Http::failedConnection()]);
        $this->actingAs($this->staff, 'web');
        $this->postJson($this->path, self::BODY)->assertExactJson(['data' => ['sms_status' => 'unknown']]);
        $this->postJson($this->path, self::BODY)->assertConflict();
        $this->postJson(str_replace('/sms', '/acknowledge', $this->path), self::BODY)->assertOk();
        $this->assertDatabaseHas('alert_receipts', ['sms_status' => 'unknown']);
    }
}
