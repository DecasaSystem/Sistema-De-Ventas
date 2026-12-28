<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** El enlace para crear otra contraseña (App\Services\RecuperarClave). */
class RecuperarClaveMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $persona, public readonly string $enlace) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Crea tu contraseña nueva de SODEGE');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.recuperar_clave', text: 'emails.recuperar_clave_texto');
    }
}
