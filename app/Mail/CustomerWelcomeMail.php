<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomerWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $subjectLine = 'Welcome to UrbanX!';
    public string $headline = 'Welcome to UrbanX!';
    public string $intro;
    public string $gifUrl;
    public string $sectionTitle = 'Explore what you can do';
    public string $sectionLead = 'Your UrbanX account is all set. Open the app to:';
    public array $bullets = [
        'Book fast, reliable rides across the city',
        'Order your favourite meals from UrbanX Eats',
        'Send parcels quickly and safely',
    ];
    public string $ctaLabel = 'Open UrbanX';
    public string $ctaUrl;
    public ?string $nextStepsText = null;

    public function __construct(public User $user)
    {
        $name = trim((string) ($user->name ?: 'there'));
        $this->intro = "Hi {$name}, thanks for joining UrbanX! Your account is ready to use.";
        $this->gifUrl = asset('images/emails/celebration.gif');
        $this->ctaUrl = rtrim((string) config('app.url', 'https://urbanv2.hawkhorizon.com'), '/');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.urbanx-onboarding',
        );
    }
}
