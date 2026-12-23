<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * El resumen del negocio por correo (Fase 4, usuario 2026-12-23): el lunes el
 * de la semana que pasó y el día 1 el del mes. Las cifras salen de
 * TableroDireccion (las mismas de Reportes → Tablero); aquí solo se pintan.
 */
class ResumenNegocioMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly array $datos) {}

    public function envelope(): Envelope
    {
        $empresa = \App\Support\PlantillasDocumento::empresa()['nombre'];

        return new Envelope(subject: "{$this->datos['titulo']} — {$empresa}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.resumen_negocio', with: ['d' => $this->datos]);
    }
}
