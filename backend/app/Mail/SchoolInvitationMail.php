<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SchoolInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $schoolName, public string $invitationUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Invitación a MateoApp');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.school-invitation', text: 'mail.school-invitation-text');
    }
}
