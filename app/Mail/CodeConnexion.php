<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email contenant un code à 6 chiffres :
 *  - motif "connexion"        : double authentification à la connexion ;
 *  - motif "reinitialisation" : mot de passe oublié.
 * Envoyé par le SMTP de Brevo (MAIL_* dans .env) ; en développement,
 * MAIL_MAILER=log l'écrit dans storage/logs/laravel.log.
 */
class CodeConnexion extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $code,
        public int $minutes,
        public string $plateforme,
        public string $motif = 'connexion',
    ) {}

    public function envelope(): Envelope
    {
        $objet = $this->motif === 'reinitialisation'
            ? "{$this->code} est votre code pour réinitialiser votre mot de passe {$this->plateforme}"
            : "{$this->code} est votre code de connexion {$this->plateforme}";

        return new Envelope(subject: $objet);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.code-connexion', text: 'emails.code-connexion-texte');
    }
}
