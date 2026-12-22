<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class TextBee
{
    public function configured(): bool
    {
        $settings = config('services.textbee');

        return config('app.env') === 'local'
            && $settings['enabled'] === true
            && is_string($settings['key']) && preg_match('/\A[!-~]+\z/', $settings['key'])
            && preg_match('/\A[a-f0-9]{24}\z/i', (string) $settings['device'])
            && filter_var($settings['email'], FILTER_VALIDATE_EMAIL)
            && preg_match('/\A\+639[0-9]{9}\z/', (string) $settings['phone']);
    }

    public function enabledFor(User $actor): bool
    {
        return $this->configured() && $actor->hasPermission('inventory.read')
            && $actor->email === config('services.textbee.email');
    }

    public function sendReminder(User $actor): string
    {
        abort_unless($this->enabledFor($actor), 403);
        $settings = config('services.textbee');
        try {
            $response = Http::asJson()->acceptJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(7)
                ->withHeaders(['x-api-key' => $settings['key'], 'Idempotency-Key' => (string) Str::uuid()])
                ->post('https://api.textbee.dev/api/v1/gateway/send-sms', [
                    'deviceId' => $settings['device'],
                    'recipients' => [$settings['phone']],
                    'message' => 'Blood Repository: A stock alert needs your attention. Sign in to the staff workspace to review it.',
                ]);
            if ($response->ok() && $response->json('data.success') === true
                && $response->json('data.recipientCount') === 1 && is_string($response->json('data.smsBatchId'))
                && filled($response->json('data.smsBatchId'))) {
                return 'queued';
            }

            return match ($response->status()) {
                401, 404, 503 => 'rejected',
                429 => 'quota',
                default => 'unknown',
            };
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
