<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Suivi du compte entreprise, envoyé à chaque étape :
 *  - "en_cours" : inscription reçue, vérification en cours ;
 *  - "valider"  : compte activé, avec le lien de l'espace professionnel ;
 *  - "a_completer" : compléments demandés, avec la liste des pièces à corriger ;
 *  - "annuler"  : demande refusée, avec le motif éventuel de l'admin.
 */
class StatutCompteEntreprise extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Envoi en arrière-plan (file "default"), nouvelles tentatives si Brevo ne répond pas */
    public int $tries = 3;

    public function __construct(
        public string $statut,
        public string $nomEntreprise,
        public string $plateforme,
        public string $lienConnexion,
        public ?string $motif = null,
        public array $aCorriger = [],
    ) {}

    public function envelope(): Envelope
    {
        $objets = [
            'en_cours' => "Inscription reçue : votre compte {$this->plateforme} est en cours de vérification",
            'valider'  => "Votre compte entreprise {$this->plateforme} est activé",
            'annuler'  => "Votre demande d'inscription sur {$this->plateforme}",
            'a_completer' => "Votre dossier {$this->plateforme} est à compléter",
        ];
        return new Envelope(subject: $objets[$this->statut] ?? $objets['en_cours']);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.statut-entreprise', text: 'emails.statut-entreprise-texte');
    }
}
