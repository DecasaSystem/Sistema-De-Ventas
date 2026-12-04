<?php

namespace App\Mail;

use App\Models\AnexoGarantia;
use App\Models\Orden;
use App\Support\PdfDelAnexo;
use App\Support\PdfOrdenUnaHoja;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CotizacionMail extends Mailable
{
    use Queueable, SerializesModels;

    private ?Orden $ordenCache = null;

    private ?AnexoGarantia $anexoCache = null;

    /**
     * Qué lleva el correo (pedido del usuario, 2026-12-04): la orden, el anexo
     * firmado o los dos en un solo correo. Por defecto solo la orden, como
     * siempre (lo que se manda solo al crear la orden no cambia). Con el anexo
     * va también la declaración de diseños especiales si se firmó con él: es
     * la misma firma.
     */
    public function __construct(
        public readonly int $ordenId,
        public readonly bool $conOrden = true,
        public readonly ?int $anexoId = null,
    ) {}

    /** "orden" | "anexo" | "ambos": lo que dicen el asunto y el cuerpo. */
    public function queLleva(): string
    {
        $conAnexo = (bool) $this->anexo();
        return $this->conOrden ? ($conAnexo ? 'ambos' : 'orden') : 'anexo';
    }

    public function envelope(): Envelope
    {
        $num     = $this->cargarOrden()->numero_orden ?? $this->ordenId;
        $empresa = \App\Support\PlantillasDocumento::empresa()['nombre'];
        $asunto  = match ($this->queLleva()) {
            'anexo' => "Anexo firmado {$empresa} — Orden #{$num}",
            'ambos' => "Tu orden y anexo firmado {$empresa} — Orden #{$num}",
            default => "Cotización {$empresa} — Orden #{$num}",
        };
        return new Envelope(subject: $asunto);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.cotizacion',
            with: ['orden' => $this->cargarOrden(), 'lleva' => $this->queLleva()],
        );
    }

    public function attachments(): array
    {
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        return [
            ...($this->conOrden ? $this->adjuntoDeLaOrden() : []),
            ...$this->adjuntosDelAnexo(),
        ];
    }

    private function anexo(): ?AnexoGarantia
    {
        if (! $this->anexoId) return null;

        return $this->anexoCache ??= AnexoGarantia::with('orden', 'cliente', 'vendedor:id,nombre')->find($this->anexoId);
    }

    /**
     * El anexo firmado y, si la lleva, la declaración. Si no se puede armar,
     * falla el envío: un correo que dice "adjunto tu anexo" sin el anexo
     * confunde al cliente (quien lo manda ve el error y prueba otra vez).
     */
    private function adjuntosDelAnexo(): array
    {
        $anexo = $this->anexo();
        if (! $anexo) return [];

        [$pdf, $nombre] = PdfDelAnexo::anexo($anexo);
        $adjuntos = [Attachment::fromData(fn () => $pdf->output(), $nombre)->withMime('application/pdf')];

        if ($anexo->tieneDeclaracion()) {
            [$dec, $nombreDec] = PdfDelAnexo::declaracion($anexo);
            $adjuntos[] = Attachment::fromData(fn () => $dec->output(), $nombreDec)->withMime('application/pdf');
        }

        return $adjuntos;
    }

    private function adjuntoDeLaOrden(): array
    {
        try {
            $orden = $this->cargarOrden();

            $firmaCliente  = $this->urlToBase64($orden->firma_url);
            $firmaVendedor = $this->urlToBase64($orden->vendedor?->firma_url);
            $logoBase64    = $this->avifToPngBase64(public_path('img/logo.avif'));

            // Sin bocetos: mismo PDF de una hoja que se imprime en la tienda,
            // y con el mismo ajuste de tamaño — si acá se generara aparte, al
            // cliente le llegaría más chico que el que se imprime en tienda.
            [$pdf] = PdfOrdenUnaHoja::generar(
                compact('orden', 'firmaCliente', 'firmaVendedor', 'logoBase64')
            );

            $num = $orden->numero_orden ?? $this->ordenId;
            return [
                Attachment::fromData(
                    fn () => $pdf->output(),
                    "cotizacion-decasa-{$num}.pdf"
                )->withMime('application/pdf'),
            ];
        } catch (\Throwable $e) {
            \Log::error('CotizacionMail: fallo al generar PDF', [
                'orden_id' => $this->ordenId,
                'error'    => $e->getMessage(),
                'file'     => $e->getFile(),
                'line'     => $e->getLine(),
            ]);
            return [];
        }
    }

    private function cargarOrden(): Orden
    {
        if ($this->ordenCache) return $this->ordenCache;

        $orden = Orden::with([
            'cliente',
            'tienda:id,nombre',
            'vendedor:id,nombre,firma_url',
            'items.producto:id,nombre,categoria',
            ...(\App\Support\Esquema::columna('orden_items', 'promocion_id') ? ['items.promocion:id,nombre'] : []),
            'pagos',
        ])->findOrFail($this->ordenId);

        $orden->total_pagado      = $orden->totalPagado();
        $orden->saldo_pendiente   = $orden->saldoPendiente();
        $orden->porcentaje_pagado = $orden->valor_total > 0
            ? min(100, round(($orden->total_pagado / $orden->valor_total) * 100))
            : 0;

        return $this->ordenCache = $orden;
    }

    private function urlToBase64(?string $url): ?string
    {
        if (! $url) return null;
        // Misma lista que el resto de PDFs. Aquí no había ninguna y la firma
        // llega escrita por el vendedor: con cualquier texto el servidor leía
        // direcciones internas o archivos propios (revisión de seguridad,
        // 2026-11-14). Y con el certificado revisado.
        if (! \App\Support\UrlsPermitidas::esFoto($url)) return null;
        try {
            $bytes = file_get_contents($url, false, stream_context_create([
                'http' => ['timeout' => 5, 'follow_location' => 0],
                'ssl'  => ['verify_peer' => true],
            ]));
            return $bytes ? 'data:image/png;base64,' . base64_encode($bytes) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function avifToPngBase64(string $path): ?string
    {
        if (! file_exists($path)) return null;
        try {
            $img  = imagecreatefromavif($path);
            ob_start();
            imagepng($img);
            $data = ob_get_clean();
            imagedestroy($img);
            return 'data:image/png;base64,' . base64_encode($data);
        } catch (\Throwable) {
            return null;
        }
    }
}
