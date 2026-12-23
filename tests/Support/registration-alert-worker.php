<?php

// Separate PHP processes exercise the same on-disk SQLite database. SMTP is
// replaced before any job can run; the marker records simulated deliveries.
use App\Jobs\SendRegistrationAlert;
use App\Services\RegistrationAlerts\AlertConfiguration;
use App\Services\RegistrationAlerts\AlertStore;
use App\Services\RegistrationAlerts\DispatchAlert;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $database, $action, $id, $marker] = $argv;
config()->set([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $database,
    'database.connections.sqlite.busy_timeout' => 100,
    'registration_alerts.enabled' => true,
    'registration_alerts.recipient' => 'internal@example.com',
    'queue.default' => 'database',
    'queue.connections.database.connection' => 'sqlite',
    'queue.connections.database.queue' => 'default',
    'mail.default' => 'smtp',
    'mail.mailers.smtp.timeout' => 20,
]);
DB::purge('sqlite');

if ($action === 'recover') {
    echo app(DispatchAlert::class)->dispatch((int) $id) ? 'claimed' : 'unclaimed';
    exit;
}

Mail::shouldReceive('mailer')->with('smtp')->andReturnSelf();
Mail::shouldReceive('to')->with('internal@example.com')->andReturnSelf();
Mail::shouldReceive('send')->andReturnUsing(function () use ($marker, $action): void {
    if ($action === 'fail-worker') {
        file_put_contents($marker, "attempt\n", FILE_APPEND | LOCK_EX);
        throw new RuntimeException('sensitive SMTP reply');
    }

    file_put_contents($marker, "sent\n", FILE_APPEND | LOCK_EX);
    usleep(250000);
});

if ($action === 'fail-worker') {
    for ($attempt = 0; $attempt < 3; $attempt++) {
        DB::table('jobs')->update(['available_at' => 0]);
        Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'default', '--once' => true, '--sleep' => 0,
        ]);
    }
    echo 'failed';
    exit;
}

$reservation = DB::table('registration_alerts')->where('id', $id)->value('reservation_id');
(new SendRegistrationAlert((int) $id, $reservation))
    ->handle(app(AlertConfiguration::class), app(AlertStore::class));
echo 'processed';
