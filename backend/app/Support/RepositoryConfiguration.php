<?php

namespace App\Support;

use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class RepositoryConfiguration
{
    public static function productionOriginValid(): bool
    {
        $url = (string) config('app.url');
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && ($parts['scheme'] ?? '') === 'https'
            && ! array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path'])
            && ($parts['path'] ?? '/') === '/'
            && self::externalHost($parts['host'] ?? '');
    }

    private static function externalHost(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        return $host !== '' && $host !== 'localhost' && ! str_ends_with($host, '.localhost')
            && ! str_starts_with($host, '127.') && ! in_array($host, ['::1', '[::1]', '0.0.0.0'], true);
    }

    public static function recoveryEnabled(): bool
    {
        if (! config('repository.password_reset_email')) {
            return false;
        }

        try {
            $mailer = Mail::mailer();
            if (! $mailer instanceof Mailer) {
                return false;
            }
            $transport = $mailer->getSymfonyTransport();
            if (config('app.env') !== 'production') {
                return $transport instanceof SmtpTransport;
            }
            if (! self::productionOriginValid() || ! $transport instanceof EsmtpTransport) {
                return false;
            }
            $stream = $transport->getStream();
            $sender = strtolower((string) config('mail.from.address'));
            if (! $stream instanceof SocketStream || ! self::externalHost($stream->getHost())) {
                return false;
            }
            $host = strtolower(rtrim($stream->getHost(), '.'));
            $ses = str_starts_with($host, 'email-smtp.') && (str_ends_with($host, '.amazonaws.com') || str_ends_with($host, '.api.aws'));
            if ($ses && (blank($transport->getUsername()) || blank($transport->getPassword()))) {
                return false;
            }

            return ($stream->isTLS() || $transport->isTlsRequired())
                && filter_var($sender, FILTER_VALIDATE_EMAIL) !== false
                && ! str_ends_with($sender, '@example.com');
        } catch (\Throwable) {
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
