<?php

use App\Models\User;
use App\Services\RegistrationAlerts\AlertStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->alertDatabase = tempnam(sys_get_temp_dir(), 'registration-alert-db-');
    $this->deliveryMarker = tempnam(sys_get_temp_dir(), 'registration-alert-mail-');
    config()->set('database.connections.sqlite.database', $this->alertDatabase);
    DB::purge('sqlite');
    Artisan::call('migrate:fresh', ['--force' => true]);
    app(AlertStore::class)->enable();
    $this->alertId = DB::table('registration_alerts')->insertGetId([
        'user_id' => User::factory()->create()->id,
        'occurred_at' => now()->utc(),
        'status' => 'pending',
    ]);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
    unlink($this->alertDatabase);
    unlink($this->deliveryMarker);
});

function competingAlertProcess(string $database, string $action, int $id, string $marker): Process
{
    return new Process([
        PHP_BINARY, base_path('tests/Support/registration-alert-worker.php'), $database, $action, (string) $id, $marker,
    ], base_path(), ['APP_ENV' => 'testing', 'LOG_CHANNEL' => 'null'], timeout: 15);
}

it('allows one concurrent recovery and one concurrent simulated SMTP delivery on real SQLite connections', function (): void {
    $processes = collect(range(1, 2))->map(fn () => competingAlertProcess(
        $this->alertDatabase, 'recover', $this->alertId, $this->deliveryMarker,
    ));
    $processes->each(fn (Process $process) => $process->start());
    $processes->each(function (Process $process): void {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    });
    expect($processes->map(fn (Process $process) => $process->getOutput())->sort()->values()->all())
        ->toBe(['claimed', 'unclaimed']);
    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseCount('registration_alerts', 1);

    $jobs = collect(range(1, 2))->map(fn () => competingAlertProcess(
        $this->alertDatabase, 'deliver', $this->alertId, $this->deliveryMarker,
    ));
    $jobs->each(fn (Process $process) => $process->start());
    $jobs->each(function (Process $process): void {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    });
    expect(file_get_contents($this->deliveryMarker))->toBe("sent\n");
    $this->assertDatabaseHas('registration_alerts', ['status' => 'sent']);
});

it('preserves a pending event during database locked and recovers after the writer releases it', function (): void {
    DB::statement('BEGIN IMMEDIATE');
    try {
        $process = competingAlertProcess($this->alertDatabase, 'recover', $this->alertId, $this->deliveryMarker);
        $process->mustRun();
        expect($process->getOutput())->toBe('unclaimed');
    } finally {
        DB::statement('ROLLBACK');
    }
    $this->assertDatabaseHas('registration_alerts', ['status' => 'pending']);
    $this->assertDatabaseCount('jobs', 0);
    $process = competingAlertProcess($this->alertDatabase, 'recover', $this->alertId, $this->deliveryMarker);
    $process->mustRun();
    expect($process->getOutput())->toBe('claimed');
    $this->assertDatabaseCount('jobs', 1);
});

it('runs three real database worker attempts and records a sanitized definitive failure', function (): void {
    $recover = competingAlertProcess($this->alertDatabase, 'recover', $this->alertId, $this->deliveryMarker);
    $recover->mustRun();
    $payload = DB::table('jobs')->sole()->payload;
    expect($payload)->not->toContain(User::sole()->email, User::sole()->name);

    $worker = competingAlertProcess($this->alertDatabase, 'fail-worker', $this->alertId, $this->deliveryMarker);
    $worker->mustRun();
    expect(file_get_contents($this->deliveryMarker))->toBe("attempt\nattempt\nattempt\n");
    $this->assertDatabaseHas('registration_alerts', ['status' => 'failed']);
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 1);
    expect(DB::table('failed_jobs')->sole()->exception)
        ->toContain('registration_alert.transport_failed')->not->toContain('sensitive SMTP reply', 'internal@example.com');
});
