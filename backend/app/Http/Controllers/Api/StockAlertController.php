<?php

namespace App\Http\Controllers\Api;

use App\Actions\StockEvaluator;
use App\Actions\TextBee;
use App\Http\Controllers\Controller;
use App\Models\AlertReceipt;
use App\Models\AuditLog;
use App\Models\StockAlert;
use App\Models\StockRule;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StockAlertController extends Controller
{
    public function rules(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('alerts.manage'), 403);
        $rules = StockRule::orderBy('id')->paginate(10);
        $rules->each(fn (StockRule $rule) => $rule->can_delete = $rule->created_by === $request->user()->id);

        return response()->json(['data' => $rules->items(), 'meta' => ['total' => $rules->total(), 'current_page' => $rules->currentPage(), 'last_page' => $rules->lastPage()], 'staff' => User::where('active', true)->whereHas('role', fn ($q) => $q->whereIn('name', ['Red Cross Administrator', 'Red Cross Personnel']))->get(['id', 'name'])]);
    }

    public function saveRule(Request $request, StockEvaluator $evaluator): JsonResponse
    {
        abort_unless($request->user()->hasPermission('alerts.manage'), 403);
        $input = $request->validate(['id' => ['nullable', 'integer'], 'version' => ['required', 'integer', 'min:0'], 'blood_type' => ['required', Rule::in(['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'])], 'component' => ['required', 'string', 'min:2', 'max:80'], 'location' => ['required', 'string', 'min:2', 'max:100'], 'threshold' => ['required', 'integer', 'between:0,999999'], 'recipient_ids' => ['bail', 'required', 'array', 'min:1', 'max:100', 'exists:users,id'], 'recipient_ids.*' => ['required', 'integer', 'distinct'], 'active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $input['recipient_ids'] = array_map('intval', $input['recipient_ids']);
        try {
            $record = DB::transaction(function () use ($request, $input, $evaluator): StockRule {
                $users = $request->user()->lockForWrite('alerts.manage', $input['recipient_ids']);
                $recipients = $users->only($input['recipient_ids']);
                abort_unless($recipients->count() === count($input['recipient_ids']) && $recipients->every(fn ($recipient) => $recipient->hasPermission('inventory.read')), 422, 'Choose active inventory staff.');
                $fields = Arr::only($input, ['blood_type', 'component', 'location', 'threshold', 'recipient_ids', 'active']);
                if (! empty($input['id'])) {
                    $record = StockRule::findOrFail($input['id']);
                    abort_unless($record->blood_type === $input['blood_type'] && $record->component === $input['component'] && $record->location === $input['location'], 422, 'A rule scope cannot be changed; disable it and create a new rule.');
                    $fields['recipient_ids'] = json_encode($input['recipient_ids'], JSON_THROW_ON_ERROR);
                    abort_if(StockRule::whereKey($record->id)->where('version', $input['version'])->update([...$fields, 'version' => DB::raw('version + 1'), 'updated_at' => now()]) !== 1, 409);
                    $record->refresh();
                } else {
                    abort_unless((int) $input['version'] === 0, 409);
                    $record = StockRule::create([...$fields, 'version' => 1, 'created_by' => $request->user()->id]);
                }
                AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'stock.rule.saved', 'subject_id' => (string) $record->id, 'reason' => $input['reason'], 'changed_fields' => ['stock_rule', 'recipients'], 'request_id' => $request->attributes->get('request_id')]);
                $evaluator->evaluate();

                return $record;
            });
        } catch (QueryException $exception) {
            if (empty($input['id']) && (string) $exception->getCode() === '23000' && StockRule::where('blood_type', $input['blood_type'])->where('component', $input['component'])->where('location', $input['location'])->exists()) {
                abort(409, 'This stock scope already has a rule.');
            }
            throw $exception;
        }

        return response()->json(['data' => $record]);
    }

    public function destroy(Request $request, int $rule, StockEvaluator $evaluator): JsonResponse
    {
        abort_unless($request->user()->hasPermission('alerts.manage'), 403);
        $input = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        DB::transaction(function () use ($request, $rule, $input, $evaluator): void {
            $actor = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->active && $actor->session_version === (int) $request->session()->get('account_session_version', 1), 401);
            abort_unless($actor->hasPermission('alerts.manage'), 403);
            $record = StockRule::whereKey($rule)->lockForUpdate()->firstOrFail();
            abort_unless($record->created_by === $actor->id, 403);
            abort_unless($record->version === (int) $input['version'], 409);
            $record->update(['active' => false, 'version' => $record->version + 1, 'archive_key' => $record->id]);
            $evaluator->evaluate($rule);
            $record->delete();
            AuditLog::create(['actor_id' => $actor->id, 'action' => 'stock.rule.deleted', 'subject_id' => (string) $rule,
                'reason' => $input['reason'], 'changed_fields' => ['active', 'deleted_at'], 'request_id' => $request->attributes->get('request_id')]);
        });

        return response()->json(['data' => ['id' => $rule, 'deleted' => true]]);
    }

    public function index(Request $request, TextBee $gateway): JsonResponse
    {
        abort_unless($request->user()->hasPermission('inventory.read'), 403);
        $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'summary' => ['sometimes', 'boolean']]);
        $recipient = (int) $request->user()->id;
        $assigned = StockRule::where('active', true)->whereJsonContains('recipient_ids', $recipient);
        $alerts = StockAlert::whereIn('stock_rule_id', (clone $assigned)->select('id'));
        $unacknowledged = (clone $alerts)->where('open', true)->whereNotExists(function ($query) use ($recipient): void {
            $query->selectRaw('1')->from('alert_receipts')->whereColumn('alert_receipts.stock_alert_id', 'stock_alerts.id')->where('user_id', $recipient)->whereNotNull('acknowledged_at');
        })->count();

        if ($request->boolean('summary')) {
            return response()->json(['unacknowledged_open_count' => $unacknowledged]);
        }

        $records = $alerts->join('stock_rules', 'stock_rules.id', '=', 'stock_alerts.stock_rule_id')
            ->orderByDesc('stock_alerts.open')->orderByDesc('stock_alerts.id')
            ->paginate(10, ['stock_alerts.id', 'stock_alerts.condition', 'stock_alerts.available_count',
                'stock_alerts.open', 'stock_alerts.resolved_at', 'stock_alerts.updated_at',
                'stock_rules.blood_type', 'stock_rules.component', 'stock_rules.location', 'stock_rules.threshold']);
        $receipts = AlertReceipt::where('user_id', $recipient)->whereIn('stock_alert_id', $records->getCollection()->modelKeys())
            ->get()->keyBy('stock_alert_id');
        $data = $records->getCollection()->map(function ($alert) use ($receipts): array {
            $receipt = $receipts->get($alert->id);

            return [...$alert->toArray(), 'acknowledged_at' => $receipt?->acknowledged_at, 'sms_status' => $receipt?->sms_status];
        });

        return response()->json(['data' => $data, 'sms_enabled' => $gateway->enabledFor($request->user()), 'meta' => ['total' => $records->total(), 'current_page' => $records->currentPage(), 'last_page' => $records->lastPage()], 'configured_scopes' => $assigned->count(), 'unacknowledged_open_count' => $unacknowledged]);
    }

    public function acknowledge(Request $request, int $alert): JsonResponse
    {
        abort_unless($request->user()->hasPermission('inventory.read'), 403);
        $input = $request->validate(['condition' => ['sometimes', Rule::in(['low_stock', 'out_of_stock'])]]);
        DB::transaction(function () use ($request, $alert, $input): void {
            [, $receipt] = $this->lockRecipient($request, $alert, $input['condition'] ?? null);
            if ($receipt->acknowledged_at !== null) {
                return;
            }
            $receipt->fill(['acknowledged_at' => now()])->save();
            AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'stock.alert.acknowledged', 'subject_id' => (string) $alert, 'changed_fields' => ['acknowledged_at'], 'request_id' => $request->attributes->get('request_id')]);
        });

        return response()->json(['data' => ['acknowledged' => true]]);
    }

    public function sms(Request $request, int $alert, TextBee $gateway): JsonResponse
    {
        abort_unless($gateway->enabledFor($request->user()), 403);
        $input = $request->validate(['condition' => ['required', Rule::in(['low_stock', 'out_of_stock'])]]);
        abort_if(array_diff(array_keys($request->all()), ['condition']) !== [], 422);

        [$actor, $receipt] = DB::transaction(function () use ($request, $alert, $input, $gateway): array {
            [$actor, $receipt] = $this->lockRecipient($request, $alert, $input['condition']);
            abort_unless($gateway->enabledFor($actor), 403);
            abort_if($receipt->acknowledged_at !== null || ! in_array($receipt->sms_status, [null, 'rejected', 'quota'], true), 409);
            $receipt->fill(['sms_status' => 'pending'])->save();
            $this->auditSms($request, $alert, 'requested');

            return [$actor, $receipt];
        });

        $status = $gateway->sendReminder($actor);
        DB::transaction(function () use ($request, $receipt, $alert, $status): void {
            $receipt->update(['sms_status' => $status]);
            $this->auditSms($request, $alert, $status);
        });

        return response()->json(['data' => ['sms_status' => $status]]);
    }

    private function auditSms(Request $request, int $alert, string $status): void
    {
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => 'stock.sms.'.$status,
            'subject_id' => (string) $alert, 'changed_fields' => ['sms_status'],
            'request_id' => $request->attributes->get('request_id')]);
    }

    /** @return array{User, AlertReceipt} */
    private function lockRecipient(Request $request, int $alert, ?string $condition): array
    {
        $ruleId = StockAlert::findOrFail($alert)->stock_rule_id;
        $actor = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
        abort_unless($actor->active && $actor->session_version === (int) $request->session()->get('account_session_version', 1), 401);
        abort_unless($actor->hasPermission('inventory.read'), 403);
        $rule = StockRule::whereKey($ruleId)->lockForUpdate()->firstOrFail();
        abort_unless($rule->active && in_array($actor->id, $rule->recipient_ids, true), 404);
        $record = StockAlert::whereKey($alert)->lockForUpdate()->firstOrFail();
        abort_unless($record->open && ($condition ?? $record->condition) === $record->condition, 409, 'The alert changed. Review its current condition.');

        return [$actor, AlertReceipt::firstOrNew(['stock_alert_id' => $alert, 'user_id' => $actor->id])];
    }

    public function reconcile(Request $request, StockEvaluator $evaluator): JsonResponse
    {
        abort_unless($request->user()->hasPermission('alerts.manage'), 403);
        DB::transaction(function () use ($request, $evaluator): void {
            $request->user()->lockForWrite('alerts.manage');
            $evaluator->evaluate();
        });

        return response()->json(['data' => ['reconciled_at' => now()->toISOString()]]);
    }
}
