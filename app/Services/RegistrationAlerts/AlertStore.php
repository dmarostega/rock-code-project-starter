<?php

namespace App\Services\RegistrationAlerts;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class AlertStore
{
    public const int LEASE_SECONDS = 300;

    /**
     * Obtain the write lock before reading, including on SQLite. All operations
     * that coordinate with pause use this same row, never a read-then-write lock.
     */
    public function controlForUpdate(): stdClass
    {
        DB::table('registration_alert_control')->where('id', 1)
            ->update(['generation' => DB::raw('generation')]);

        return DB::table('registration_alert_control')->where('id', 1)->firstOrFail();
    }

    public function enable(): void
    {
        DB::transaction(function (): void {
            $this->controlForUpdate();
            DB::table('registration_alert_control')->where('id', 1)->update(['enabled' => true]);
        });
    }

    public function pause(): void
    {
        DB::transaction(function (): void {
            $this->controlForUpdate();
            DB::table('registration_alert_control')->where('id', 1)->update([
                'enabled' => false,
                'generation' => DB::raw('generation + 1'),
            ]);
        });
    }

    public function reserve(int $id, bool $retryFailed = false): ?string
    {
        return DB::transaction(function () use ($id, $retryFailed): ?string {
            $control = $this->controlForUpdate();

            if (! $control->enabled) {
                return null;
            }

            $reservation = (string) Str::uuid();
            $claimed = DB::table('registration_alerts')->where('id', $id)
                ->where(function (Builder $query) use ($control, $retryFailed): void {
                    $query->where('status', 'pending')
                        ->orWhere(function (Builder $query) use ($control): void {
                            $query->where('status', 'queued')->where(function (Builder $query) use ($control): void {
                                $query->where('reserved_until', '<=', now()->utc())
                                    ->orWhere('generation', '!=', $control->generation);
                            });
                        })
                        ->orWhere(function (Builder $query): void {
                            $query->where('status', 'sending')->where('reserved_until', '<=', now()->utc());
                        });

                    if ($retryFailed) {
                        $query->orWhere('status', 'failed');
                    }
                })->update([
                    'status' => 'queued',
                    'reservation_id' => $reservation,
                    'generation' => $control->generation,
                    'reserved_until' => now()->utc()->addSeconds(self::LEASE_SECONDS),
                ]);

            return $claimed === 1 ? $reservation : null;
        });
    }

    public function beginDelivery(int $id, string $reservation): ?stdClass
    {
        return DB::transaction(function () use ($id, $reservation): ?stdClass {
            $control = $this->controlForUpdate();

            if (! $control->enabled) {
                return null;
            }

            $claimed = $this->reserved($id, $reservation)
                ->where('generation', $control->generation)
                ->where('status', 'queued')->where('reserved_until', '>', now()->utc())
                ->update(['status' => 'sending', 'reserved_until' => now()->utc()->addSeconds(self::LEASE_SECONDS)]);

            return $claimed === 1 ? DB::table('registration_alerts')->find($id) : null;
        });
    }

    public function retry(int $id, string $reservation): void
    {
        $this->reserved($id, $reservation)->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'queued']);
    }

    public function defer(int $id, string $reservation): void
    {
        $this->reserved($id, $reservation)->where('status', 'queued')->update(['status' => 'pending']);
    }

    public function sent(int $id, string $reservation): void
    {
        $this->reserved($id, $reservation)->where('status', 'sending')
            ->update(['status' => 'sent', 'sent_at' => now()->utc()]);
    }

    public function failed(int $id, string $reservation): void
    {
        $this->reserved($id, $reservation)
            ->where('generation', DB::table('registration_alert_control')->select('generation')->where('id', 1))
            ->whereIn('status', ['queued', 'sending'])->update(['status' => 'failed']);
    }

    private function reserved(int $id, string $reservation): Builder
    {
        return DB::table('registration_alerts')->where('id', $id)->where('reservation_id', $reservation);
    }
}
