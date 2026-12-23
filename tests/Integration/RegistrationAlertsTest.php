<?php

use App\Actions\Fortify\CreateNewUser;
use App\Jobs\SendRegistrationAlert;
use App\Mail\NewRegistration;
use App\Models\User;
use App\Services\RegistrationAlerts\AlertConfiguration;
use App\Services\RegistrationAlerts\AlertStore;
use App\Services\RegistrationAlerts\DispatchAlert;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set([
        'registration_alerts.enabled' => true,
        'registration_alerts.recipient' => 'internal@example.com',
        'queue.default' => 'database',
        'mail.default' => 'smtp',
        'mail.mailers.smtp.timeout' => 20,
        'app_settings.public_name' => 'Produto Teste',
        'app.timezone' => 'America/Sao_Paulo',
        'growth.enabled' => false,
        'app_settings.flags.growth_tracking' => false,
        'ga.enabled' => false,
    ]);
    Queue::fake();
    Mail::fake();
    app(AlertStore::class)->enable();
});

function registrationInput(): array
{
    return [
        'name' => 'Pessoa Privada',
        'email' => 'pessoa@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ];
}

function registeredAlertJob(): SendRegistrationAlert
{
    app(CreateNewUser::class)->create(registrationInput());

    return Queue::pushed(SendRegistrationAlert::class)->last();
}

function deliverAlert(SendRegistrationAlert $job): void
{
    $job->handle(app(AlertConfiguration::class), app(AlertStore::class));
}

it('preserves the real Fortify HTTP lifecycle and commits before dispatch', function (): void {
    Event::fake([Registered::class]);
    $sessionId = session()->getId();

    $this->post('/register', registrationInput())->assertRedirect('/dashboard')->assertSessionHasNoErrors();

    $user = User::sole();
    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($sessionId)
        ->and(Hash::check('password', $user->password))->toBeTrue()
        ->and($user->email_verified_at)->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
    Event::assertDispatchedTimes(Registered::class, 1);
    Queue::assertPushed(SendRegistrationAlert::class, 1);
    $this->assertDatabaseCount('registration_alerts', 1);
    $this->assertDatabaseCount('growth_events', 0);

    deliverAlert(Queue::pushed(SendRegistrationAlert::class)->sole());
    Mail::assertSent(NewRegistration::class, fn ($mail): bool => $mail->hasTo('internal@example.com'));
    $this->assertDatabaseHas('registration_alerts', ['status' => 'sent']);
});

it('does not dispatch until an outer real transaction commits', function (): void {
    DB::beginTransaction();
    app(CreateNewUser::class)->create(registrationInput());
    Queue::assertNothingPushed();
    DB::commit();
    Queue::assertPushed(SendRegistrationAlert::class, 1);
});

it('rolls back user and pending event without dispatch', function (): void {
    DB::beginTransaction();
    app(CreateNewUser::class)->create(registrationInput());
    DB::rollBack();

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('registration_alerts', 0);
    Queue::assertNothingPushed();
});

it('rolls back the user when persistence of its event fails', function (): void {
    DB::statement("CREATE TRIGGER reject_alert BEFORE INSERT ON registration_alerts BEGIN SELECT RAISE(ABORT, 'test rejection'); END");
    expect(fn () => app(CreateNewUser::class)->create(registrationInput()))->toThrow(QueryException::class);
    $this->assertDatabaseCount('users', 0);
    Queue::assertNothingPushed();
});

it('enforces one logical event per user in SQLite', function (): void {
    registeredAlertJob();
    $alert = DB::table('registration_alerts')->first();
    expect(fn () => DB::table('registration_alerts')->insert([
        'user_id' => $alert->user_id, 'occurred_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('rejects blocked and invalid public registrations without an event', function (): void {
    $this->post('/register', [...registrationInput(), 'email' => 'invalid'])->assertSessionHasErrors('email');
    config()->set('app_settings.flags.public_registration', false);
    $this->post('/register', registrationInput())->assertNotFound();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('registration_alerts', 0);
    Queue::assertNothingPushed();
});

it('excludes internal creations and never backfills', function (): void {
    User::factory()->create();
    config()->set('registration_alerts.enabled', false);
    app(CreateNewUser::class)->create(registrationInput());
    config()->set('registration_alerts.enabled', true);
    $this->artisan('registration-alerts enable')->assertSuccessful();
    $this->artisan('registration-alerts recover')->assertSuccessful();
    $this->assertDatabaseCount('registration_alerts', 0);
    Queue::assertNothingPushed();
});

it('does not enroll or break HTTP registration with incomplete delivery configuration', function (string $key, mixed $value): void {
    Log::spy();
    config()->set($key, $value);
    $this->post('/register', registrationInput())->assertRedirect('/dashboard');
    $this->assertAuthenticated();
    $this->assertDatabaseCount('registration_alerts', 0);
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('warning')->once()->with('registration_alert.configuration_invalid', Mockery::on(
        fn ($context): bool => array_keys($context) === ['reason'],
    ));
})->with([
    ['registration_alerts.recipient', null],
    ['registration_alerts.recipient', 'invalid'],
    ['queue.default', 'sync'],
    ['queue.connections.database.retry_after', 30],
    ['queue.connections.database.retry_after', 300],
    ['mail.default', 'log'],
    ['mail.mailers.smtp.timeout', 30],
    ['mail.mailers.smtp.timeout', null],
    ['mail.mailers.smtp.timeout', '20s'],
    ['mail.mailers.smtp.timeout', INF],
    ['mail.mailers.smtp.timeout', NAN],
    ['mail.mailers.smtp.url', 'smtp://localhost:2525?timeout=45'],
    ['mail.mailers.smtp.url', 'smtp://localhost:2525?timeout=20s'],
    ['mail.mailers.smtp.url', 'smtp://localhost:2525?timeout=1e309'],
    ['mail.mailers.smtp.url', 'smtp://localhost:2525?timeout=0.9'],
    ['mail.mailers.smtp.url', 'invalid://'],
]);

it('preserves HTTP login after post-commit queue failure and permits recovery after its lease', function (): void {
    $queue = Queue::getFacadeRoot();
    Queue::shouldReceive('connection')->with('database')->once()->andThrow(new RuntimeException('secret SMTP address'));
    $this->post('/register', registrationInput())->assertRedirect('/dashboard');
    $this->assertAuthenticated();
    $this->assertDatabaseHas('registration_alerts', ['status' => 'queued']);
    expect(DB::transactionLevel())->toBe(0);

    Queue::swap($queue);
    $this->artisan('registration-alerts recover')->assertSuccessful();
    Queue::assertNothingPushed();
    $this->travel(301)->seconds();
    $this->artisan('registration-alerts recover')->assertSuccessful();
    $job = Queue::pushed(SendRegistrationAlert::class)->sole();
    deliverAlert($job);
    $this->assertDatabaseCount('registration_alerts', 1);
    Mail::assertSentCount(1);
});

it('pauses old jobs and requires explicit recovery using the new recipient', function (): void {
    $old = registeredAlertJob();
    $this->artisan('registration-alerts pause')->assertSuccessful();
    deliverAlert($old);
    Mail::assertNothingSent();
    config()->set('registration_alerts.recipient', 'new-internal@example.com');
    $this->artisan('registration-alerts enable')->assertSuccessful();
    deliverAlert($old);
    Mail::assertNothingSent();
    Queue::assertPushed(SendRegistrationAlert::class, 1);
    $this->artisan('registration-alerts recover')->assertSuccessful();
    deliverAlert(Queue::pushed(SendRegistrationAlert::class)->last());
    $old->failed(new RuntimeException('late'));
    deliverAlert($old);
    Mail::assertSentCount(1);
    Mail::assertSent(NewRegistration::class, fn ($mail): bool => $mail->hasTo('new-internal@example.com'));
    $this->assertDatabaseHas('registration_alerts', ['status' => 'sent']);
});

it('preserves pending events with invalid processing configuration for explicit recovery', function (): void {
    $old = registeredAlertJob();
    config()->set('registration_alerts.recipient', 'invalid');
    deliverAlert($old);
    Mail::assertNothingSent();
    $this->assertDatabaseHas('registration_alerts', ['status' => 'pending']);
    config()->set('registration_alerts.recipient', 'internal@example.com');
    $this->artisan('registration-alerts recover')->assertSuccessful();
    deliverAlert($old);
    Mail::assertNothingSent();
    deliverAlert(Queue::pushed(SendRegistrationAlert::class)->last());
    Mail::assertSentCount(1);
});

it('cascades user deletion and makes its job a no-op', function (): void {
    $job = registeredAlertJob();
    User::sole()->delete();
    deliverAlert($job);
    $this->assertDatabaseCount('registration_alerts', 0);
    Mail::assertNothingSent();
});

it('rejects duplicate jobs while sending and after success', function (): void {
    $job = registeredAlertJob();
    $store = app(AlertStore::class);
    expect($store->beginDelivery($job->alertId, $job->reservationId))->not->toBeNull();
    deliverAlert($job);
    expect(app(DispatchAlert::class)->dispatch($job->alertId))->toBeFalse();
    Mail::assertNothingSent();
    $store->sent($job->alertId, $job->reservationId);
    deliverAlert($job);
    Mail::assertNothingSent();
});

it('holds an in-flight lease across pause and reclaims it only after expiration', function (): void {
    $old = registeredAlertJob();
    $store = app(AlertStore::class);
    $store->beginDelivery($old->alertId, $old->reservationId);
    $store->pause();
    $store->enable();
    expect(app(DispatchAlert::class)->dispatch($old->alertId))->toBeFalse();
    $this->travel(301)->seconds();
    expect(app(DispatchAlert::class)->dispatch($old->alertId))->toBeTrue();
    $old->failed(new RuntimeException('late'));
    $this->assertDatabaseHas('registration_alerts', ['status' => 'queued']);
    deliverAlert($old);
    deliverAlert(Queue::pushed(SendRegistrationAlert::class)->last());
    Mail::assertSentCount(1);
});

it('retries transport failure and requires explicit recovery of a definitive failure', function (): void {
    $job = registeredAlertJob();
    $mail = Mail::getFacadeRoot();
    Mail::shouldReceive('mailer')->with('smtp')->times(3)->andReturnSelf();
    Mail::shouldReceive('to')->with('internal@example.com')->times(3)->andReturnSelf();
    Mail::shouldReceive('send')->times(3)->andThrow(new RuntimeException('private reply'));
    for ($attempt = 0; $attempt < 3; $attempt++) {
        expect(fn () => deliverAlert($job))->toThrow(RuntimeException::class, 'registration_alert.transport_failed');
    }
    $job->failed(new RuntimeException('final'));
    $this->assertDatabaseHas('registration_alerts', ['status' => 'failed']);
    expect(app(DispatchAlert::class)->dispatch($job->alertId))->toBeFalse();
    $this->artisan('registration-alerts recover --retry-failed')->assertSuccessful();
    Mail::swap($mail);
    deliverAlert($job);
    Mail::assertNothingSent();
    deliverAlert(Queue::pushed(SendRegistrationAlert::class)->last());
    Mail::assertSentCount(1);
});

it('presents only product, user ID and the original instant in the configured timezone', function (): void {
    $mail = new NewRegistration(42, '2026-12-23 15:00:00');
    expect($mail->envelope()->subject)->toBe('Produto Teste — Novo cadastro');
    $body = $mail->render();
    expect($body)->toContain('Produto Teste', 'Novo cadastro', '42', '23/12/2026 12:00:00 America/Sao_Paulo')
        ->not->toContain('pessoa@example.com', 'Pessoa Privada', 'password', 'http', 'verificado');
});

it('starts paused and prevents enabling invalid configuration', function (): void {
    app(AlertStore::class)->pause();
    app(CreateNewUser::class)->create(registrationInput());
    $this->assertDatabaseCount('registration_alerts', 0);
    config()->set('queue.default', 'sync');
    $this->artisan('registration-alerts enable')->assertFailed();
    $this->artisan('registration-alerts status')->assertSuccessful();
    $this->artisan('registration-alerts unknown')->assertFailed();
});

it('keeps SMTP timeout compatible with existing password-reset notifications without connecting', function (): void {
    $manager = new MailManager(app());
    $transport = $manager->mailer('smtp')->getSymfonyTransport();
    expect($transport->getStream()->getTimeout())->toBe(20.0);

    $mail = Mail::getFacadeRoot();
    $mailer = $manager->mailer('array');
    Mail::swap($manager);
    $user = User::factory()->create();
    config()->set('mail.default', 'array');
    $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');
    expect($mailer->getSymfonyTransport()->messages())->toHaveCount(1);
    Mail::swap($mail);
    $this->assertDatabaseCount('registration_alerts', 0);
});

it('accepts effective numeric SMTP URL timeouts without truncation', function (string $timeout, float $expected): void {
    config()->set('mail.mailers.smtp.url', 'smtp://localhost:2525?timeout='.$timeout);
    expect(app(AlertConfiguration::class)->problem())->toBeNull();

    $transport = (new MailManager(app()))->mailer('smtp')->getSymfonyTransport();
    expect($transport->getStream()->getTimeout())->toBe($expected);
})->with([
    ['1', 1.0],
    ['20', 20.0],
    ['29.9', 29.9],
]);

it('defers an existing event with a malformed SMTP timeout until explicit recovery', function (): void {
    $old = registeredAlertJob();
    config()->set('mail.mailers.smtp.url', 'smtp://localhost:2525?timeout=20s');
    deliverAlert($old);
    Mail::assertNothingSent();
    $this->assertDatabaseHas('registration_alerts', ['status' => 'pending']);

    config()->set('mail.mailers.smtp.url', 'smtp://localhost:2525?timeout=20');
    $this->artisan('registration-alerts recover')->assertSuccessful();
    deliverAlert(Queue::pushed(SendRegistrationAlert::class)->last());
    Mail::assertSentCount(1);
    $this->assertDatabaseHas('registration_alerts', ['status' => 'sent']);
});
