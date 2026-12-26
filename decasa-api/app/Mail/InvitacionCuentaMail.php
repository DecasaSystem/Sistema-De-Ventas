<?php

namespace App\Mail;

use App\Support\PlantillasDocumento;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** El enlace para que un trabajador entre al programa con su propio correo. */
class InvitacionCuentaMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $persona, public readonly string $quien, public readonly string $enlace) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: PlantillasDocumento::empresa()['nombre'] . ' — Tu cuenta para entrar a SODEGE');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.invitacion_cuenta');
    }
}
