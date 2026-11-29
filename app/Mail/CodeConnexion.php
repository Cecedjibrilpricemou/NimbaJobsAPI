<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email contenant le code de connexion à 6 chiffres.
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
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->code} est votre code de connexion {$this->plateforme}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.code-connexion', text: 'emails.code-connexion-texte');
    }
}
