<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class NewRegistration extends Mailable
{
    public function __construct(public int $userId, public string $occurredAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('app_settings.public_name').' — Novo cadastro');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.new-registration', with: [
            'productName' => config('app_settings.public_name'),
            'eventTime' => CarbonImmutable::parse($this->occurredAt, 'UTC')->setTimezone(config('app.timezone'))
                ->format('d/m/Y H:i:s e'),
        ]);
    }
}
