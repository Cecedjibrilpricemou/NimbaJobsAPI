<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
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
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->objet);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.simple', text: 'emails.simple-texte');
    }
}
