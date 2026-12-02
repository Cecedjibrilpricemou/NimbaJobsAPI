<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Point 5 — email d'étape du suivi de stage (dossier ouvert, convention, suivi, attestation…). */
class NotificationStage extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public string $objet,
        public string $salutation,
        public string $titre,
        public array $lignes,
        public string $libelleBouton,
        public string $lien,
        public string $plateforme,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->objet);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.stage', text: 'emails.stage-texte');
    }
}
