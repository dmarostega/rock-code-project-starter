<?php

namespace App\Services\RegistrationAlerts;

use App\Jobs\SendRegistrationAlert;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

class DispatchAlert
{
    public function __construct(private AlertConfiguration $configuration, private AlertStore $store) {}

    public function dispatch(int $id, bool $retryFailed = false): bool
    {
        try {
            if ($this->configuration->problem() !== null) {
                return false;
            }

            $reservation = $this->store->reserve($id, $retryFailed);

            if ($reservation === null) {
                return false;
            }

            Queue::connection('database')->push(
                new SendRegistrationAlert($id, $reservation),
                queue: config('queue.connections.database.queue', 'default'),
            );

            return true;
        } catch (Throwable) {
            // A push may have succeeded before throwing. Keep its lease to avoid
            // racing that job; explicit recovery can reclaim it after expiration.
            rescue(fn () => Log::warning('registration_alert.dispatch_failed', ['alert_id' => $id]), report: false);

            return false;
        }
    }
}
