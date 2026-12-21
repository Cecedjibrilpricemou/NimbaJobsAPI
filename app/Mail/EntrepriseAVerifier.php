<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Email à l'admin : une entreprise attend la vérification de son dossier (nouveau ou complété). */
class EntrepriseAVerifier extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public string $nomEntreprise,
        public string $forme,
        public string $pays,
        public string $plateforme,
        public string $lienDossier,
        public bool $complete = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->complete
            ? "Dossier complété à vérifier : {$this->nomEntreprise}"
            : "Nouvelle entreprise à vérifier : {$this->nomEntreprise}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.entreprise-a-verifier', text: 'emails.entreprise-a-verifier-texte');
    }
}
