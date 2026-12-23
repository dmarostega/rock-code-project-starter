<?php

use App\Jobs\SendRegistrationAlert;
use Illuminate\Support\Facades\Queue;

it('keeps alerts disabled and paused on a default installation', function (): void {
    Queue::fake();
    expect(config('registration_alerts.enabled'))->toBeFalse();
    $this->assertDatabaseHas('registration_alert_control', ['id' => 1, 'enabled' => false]);
    $this->post('/register', [
        'name' => 'Cadastro Padrão', 'email' => 'default@example.com',
        'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect('/dashboard');
    $this->assertAuthenticated();
    $this->assertDatabaseCount('registration_alerts', 0);
    Queue::assertNotPushed(SendRegistrationAlert::class);
});
