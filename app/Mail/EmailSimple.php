<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Lot Confiance : email simple (titre, quelques lignes, un bouton facultatif).
 * Sert aux signalements, aux décisions de l'admin et à la confirmation de candidature.
 */
class EmailSimple extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @param string[] $lignes */
    public function __construct(
        public string $objet,
        public string $salutation,
        public string $titre,
        public array $lignes,
        public string $plateforme,
        public string $rubrique,
        public ?string $libelleBouton = null,
        public ?string $lien = null,
        public ?string $encadre = null,
        /** Lot 6.2 : invitation calendrier (.ics) jointe */
        public ?string $ics = null,
    ) {}

    public function attachments(): array
    {
        return $this->ics
            ? [Attachment::fromData(fn () => $this->ics, 'entretien.ics')->withMime('text/calendar; charset=utf-8; method=PUBLISH')]
            : [];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->objet);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.simple', text: 'emails.simple-texte');
    }
}
