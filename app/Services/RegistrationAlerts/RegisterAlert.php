<?php

namespace App\Services\RegistrationAlerts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RegisterAlert
{
    public function __construct(
        private AlertConfiguration $configuration,
        private AlertStore $store,
        private DispatchAlert $dispatcher,
    ) {}

    /** Called only by public registration, inside the user's transaction. */
    public function record(User $user): void
    {
        $problem = $this->configuration->problem();

        if ($problem !== null) {
            if ($problem !== 'module_disabled') {
                rescue(fn () => Log::warning('registration_alert.configuration_invalid', ['reason' => $problem]), report: false);
            }

            return;
        }

        if (! $this->store->controlForUpdate()->enabled) {
            return;
        }

        $id = DB::table('registration_alerts')->insertGetId([
            'user_id' => $user->getKey(),
            'occurred_at' => now()->utc(),
            'status' => 'pending',
        ]);

        DB::afterCommit(fn () => $this->dispatcher->dispatch($id));
    }
}
