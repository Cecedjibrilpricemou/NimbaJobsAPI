<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * Alerte quotidienne : nouvelles offres qui correspondent au profil.
 * Contient un lien de désinscription en un clic (et l'en-tête
 * List-Unsubscribe reconnu par les messageries).
 */
class AlerteOffres extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @param array<int, array{titre: string, entreprise: string, lieu: string, type: string, lien: string, raisons: string}> $offres */
    public function __construct(
        public string $prenom,
        public array $offres,
        public string $plateforme,
        public string $lienDesinscription,
        public string $lienToutesOffres,
    ) {}

    public function envelope(): Envelope
    {
        $n = count($this->offres);
        $objet = $n > 1 ? "{$n} nouvelles offres pour vous sur {$this->plateforme}" : "Une nouvelle offre pour vous sur {$this->plateforme}";
        return new Envelope(subject: $objet);
    }

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => "<{$this->lienDesinscription}>"]);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.alerte-offres', text: 'emails.alerte-offres-texte');
    }
}
