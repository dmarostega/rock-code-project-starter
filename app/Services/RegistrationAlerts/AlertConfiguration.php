<?php

namespace App\Services\RegistrationAlerts;

use Illuminate\Support\ConfigurationUrlParser;
use Throwable;

class AlertConfiguration
{
    public function problem(): ?string
    {
        if (! config('registration_alerts.enabled')) {
            return 'module_disabled';
        }

        if (! filter_var(config('registration_alerts.recipient'), FILTER_VALIDATE_EMAIL)) {
            return 'invalid_recipient';
        }

        $retryAfter = (int) config('queue.connections.database.retry_after');

        if (config('queue.default') !== 'database'
            || config('queue.connections.database.driver') !== 'database'
            || $retryAfter <= 30 || $retryAfter >= AlertStore::LEASE_SECONDS) {
            return 'invalid_database_queue';
        }

        if (! $this->smtpIsValid()) {
            return 'invalid_smtp_configuration';
        }

        return null;
    }

    private function smtpIsValid(): bool
    {
        try {
            // Match Laravel's URL precedence, including query-string timeouts.
            $smtp = (new ConfigurationUrlParser)->parseConfiguration(config('mail.mailers.smtp', []));
            $timeout = $smtp['timeout'] ?? null;

            return config('mail.default') === 'smtp'
                && ($smtp['driver'] ?? $smtp['transport'] ?? null) === 'smtp'
                && ! empty($smtp['host'])
                && (int) ($smtp['port'] ?? 0) > 0
                && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false
                && is_numeric($timeout)
                && is_finite((float) $timeout)
                && (float) $timeout >= 1
                && (float) $timeout < 30;
        } catch (Throwable) {
            return false;
        }
    }
}
