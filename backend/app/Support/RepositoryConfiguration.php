<?php

namespace App\Support;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

final class RepositoryConfiguration
{
    public static function recoveryEnabled(): bool
    {
        if (! config('repository.password_reset_email')) {
            return false;
        }

        try {
            return Mail::mailer()->getSymfonyTransport() instanceof SmtpTransport;
        } catch (\Exception) {
            return false;
        }
    }

    public static function backupTime(): ?string
    {
        $time = config('repository.backup_at');
        $driver = config('database.connections.'.config('database.default').'.driver');

        return $driver === 'sqlite' && is_string($time) && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time)
            ? $time
            : null;
    }
}
