<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class TesterInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<int, string> $projectNames */
    public function __construct(
        public string $testerName,
        public string $accessKey,
        public string $loginUrl,
        public array $projectNames,
        public ?Carbon $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your WorkOS tester access');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.tester-invitation',
            text: 'emails.tester-invitation-text',
        );
    }
}
