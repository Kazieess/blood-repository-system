<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class RecoverStaffPassword extends Command
{
    protected $signature = 'app:recover-staff-password';

    protected $description = 'Assist a different active staff account with a supervised local password reset';

    public function handle(): int
    {
        if (! app()->environment('local', 'testing') || ! $this->input->isInteractive()) {
            $this->error('Assisted recovery requires an interactive local development terminal.');

            return self::FAILURE;
        }

        $adminEmail = trim((string) $this->ask('System Administrator email'));
        $credential = (string) $this->secret('Administrator password', false);
        $admin = User::where('email', $adminEmail)->first();
        if (! $admin?->hasPermission('users.manage') || ! Hash::check($credential, $admin->password)) {
            $this->error('Administrator authentication failed.');

            return self::FAILURE;
        }

        $email = trim((string) $this->ask('Verified staff account email'));
        $target = User::where('email', $email)->where('active', true)->first();
        if (! $target || $target->is($admin)) {
            $this->error('Choose a different active staff account.');

            return self::FAILURE;
        }

        $this->line('Keep the terminal supervised. The verified account holder enters both hidden fields.');
        $password = $this->secret('New staff password', false);
        $confirmation = $this->secret('Confirm new staff password', false);
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            ['password' => ['required', 'confirmed', 'max:128', Password::min(12)->mixedCase()->numbers()->symbols()]],
        );
        if ($validator->fails()) {
            $this->error('Enter matching passwords of 12 to 128 characters with upper and lowercase letters, a number and a symbol.');

            return self::FAILURE;
        }

        $saved = DB::transaction(function () use ($admin, $target, $credential, $password): bool {
            $users = User::whereKey([$admin->id, $target->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($admin->id);
            $user = $users->get($target->id);
            if (! $actor?->hasPermission('users.manage') || ! Hash::check($credential, $actor->password)
                || ! $user?->active || $user->version !== $target->version) {
                return false;
            }

            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'version' => $user->version + 1,
                'session_version' => $user->session_version + 1,
            ])->save();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            AuditLog::create([
                'action' => 'staff.password_recovered', 'actor_id' => $actor->id, 'subject_id' => (string) $user->id,
                'reason' => 'Supervised local account recovery.', 'changed_fields' => ['password_changed'],
                'request_id' => (string) Str::uuid(),
            ]);

            return true;
        });
        if (! $saved) {
            $this->error('Account details changed during recovery. Start again.');

            return self::FAILURE;
        }

        $this->info('Password updated. Sign in with the new password.');

        return self::SUCCESS;
    }
}
