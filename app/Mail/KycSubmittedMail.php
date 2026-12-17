<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class KycSubmittedMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $subjectLine = "We've received your details — UrbanX";
    public string $headline = "We've received your details";
    public string $intro;
    public string $gifUrl;
    public string $sectionTitle = 'Get familiar with the platform';
    public string $sectionLead;
    public array $bullets;
    public string $ctaLabel = 'Open the app';
    public string $ctaUrl;
    public string $nextStepsText;

    public function __construct(public User $user, public string $partnerType = 'driver', ?string $businessName = null)
    {
        $name = trim((string) ($businessName ?: $user->name ?: 'there'));
        $this->gifUrl = asset('images/emails/celebration.gif');
        $this->ctaUrl = rtrim((string) config('app.url', 'https://urbanv2.hawkhorizon.com'), '/');

        if ($partnerType === 'restaurant') {
            $this->intro = "Hi {$name}, thanks for submitting your restaurant verification documents on UrbanX Eats. Our team is reviewing your details and will contact you with an update soon.";
            $this->sectionLead = 'You can already access the UrbanX Partner app to:';
            $this->bullets = [
                'Track your verification status in the partner app',
                'Prepare your menu items, pricing, and store hours',
                'Get ready to receive UrbanX Eats orders once approved',
            ];
            $this->nextStepsText = "Reviews usually take up to 24–48 hours. We'll notify you as soon as it's complete so your restaurant can go live and start receiving orders.";
        } elseif ($partnerType === 'rider') {
            $this->intro = "Hi {$name}, thanks for submitting your food delivery rider KYC documents on the UrbanX platform. Our team is reviewing your details and will contact you with an update soon.";
            $this->sectionLead = 'You can already access the UrbanX Delivery app to:';
            $this->bullets = [
                'Track your document review progress',
                'Review delivery guidelines and helpful tips',
                'Get familiar with the app before you go online',
            ];
            $this->nextStepsText = "Reviews usually take up to 24–48 hours. We'll notify you as soon as it's complete so you can get online and start earning.";
        } else {
            $this->intro = "Hi {$name}, thanks for submitting your driver KYC documents on the UrbanX platform. Our team is reviewing your details and will contact you with an update soon.";
            $this->sectionLead = 'You can already access the UrbanX Driver app to:';
            $this->bullets = [
                'Track your document review progress',
                'Review ride guidelines and helpful tips',
                'Get familiar with the app before you start driving',
            ];
            $this->nextStepsText = "Reviews usually take up to 24–48 hours. We'll notify you as soon as it's complete so you can get online and start earning.";
        }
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
