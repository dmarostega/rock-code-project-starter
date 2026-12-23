<?php

namespace App\Jobs;

use App\Mail\NewRegistration;
use App\Services\RegistrationAlerts\AlertConfiguration;
use App\Services\RegistrationAlerts\AlertStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendRegistrationAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [30, 60];

    public function __construct(public int $alertId, public string $reservationId) {}

    public function handle(AlertConfiguration $configuration, AlertStore $store): void
    {
        if (($problem = $configuration->problem()) !== null) {
            $store->defer($this->alertId, $this->reservationId);
            Log::warning('registration_alert.delivery_blocked', ['alert_id' => $this->alertId, 'reason' => $problem]);

            return;
        }

        $alert = $store->beginDelivery($this->alertId, $this->reservationId);

        if ($alert === null) {
            return;
        }

        try {
            Mail::mailer('smtp')->to(config('registration_alerts.recipient'))
                ->send(new NewRegistration($alert->user_id, $alert->occurred_at));
        } catch (Throwable) {
            $store->retry($this->alertId, $this->reservationId);

            // Never persist SMTP replies, addresses or credentials in failed_jobs.
            throw new RuntimeException('registration_alert.transport_failed');
        }

        $store->sent($this->alertId, $this->reservationId);
    }

    public function failed(?Throwable $exception): void
    {
        app(AlertStore::class)->failed($this->alertId, $this->reservationId);
        Log::warning('registration_alert.job_failed', ['alert_id' => $this->alertId]);
    }
}
