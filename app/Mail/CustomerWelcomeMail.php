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

    public string $subjectLine = 'Welcome to Urban!';
    public string $headline = 'Welcome to Urban!';
    public string $intro;
    public string $gifUrl;
    public string $sectionTitle = 'Explore what you can do';
    public string $sectionLead = 'Your Urban account is all set. Open the app to:';
    public array $bullets = [
        'Book fast, reliable rides across the city',
        'Order your favourite meals from Urban Eats',
        'Send parcels quickly and safely',
    ];
    public string $ctaLabel = 'Open Urban';
    public string $ctaUrl;
    public ?string $nextStepsText = null;

    public function __construct(public User $user)
    {
        $name = trim((string) ($user->name ?: 'there'));
        $this->intro = "Hi {$name}, thanks for joining Urban! Your account is ready to use.";
        $this->gifUrl = asset('images/emails/celebration.gif');
        $this->ctaUrl = (string) (env('URBAN_APP_URL') ?: '#');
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
