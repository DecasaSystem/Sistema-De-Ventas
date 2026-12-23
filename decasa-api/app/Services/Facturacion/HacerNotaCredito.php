<?php

namespace App\Services\Facturacion;

use App\Models\FacturaElectronica;
use App\Models\NotaCreditoElectronica;
use App\Models\Usuario;
use App\Services\Alegra\ClienteAlegra;
use App\Services\Alegra\SinRespuestaDeAlegra;
use App\Support\ReglasFacturacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Nota crédito desde el sistema (usuario, 2026-12-22: "el facturador, desde
 * Diferencias"). Una orden facturada que bajó de valor o se canceló sale en
 * Diferencias; el sistema propone la nota y el facturador la revisa y la hace.
 *
 * - Orden cancelada → "Anular la factura" con las mismas líneas de la factura.
 * - Bajó de valor → devolución o rebaja por la diferencia, en una línea con el
 *   motivo (el facturador puede cambiar el valor y el tipo).
 *
 * Sigue el modo de las facturas: en "borrador" queda en Alegra sin mandarse a
 * la DIAN; en "emitir" sale firmada. Alegra no tiene idempotencia: una nota sin
 * respuesta queda "incierta" y no se reintenta sola (se revisa en Alegra).
 *
 * No mueve plata del sistema: la orden ya bajó; esto solo lo pone en Alegra.
 */
class HacerNotaCredito
{
    public function __construct(private ClienteAlegra $alegra) {}

    /** Lo que vale hoy lo facturado (la orden, o el pago si la factura era por pago). */
    public static function valorDeHoy(FacturaElectronica $f): float
    {
        if ($f->orden?->estado === 'cancelado') return 0.0;
        return $f->pago_id ? (float) ($f->pago?->monto ?? $f->valor_sistema) : (float) ($f->orden?->valor_total ?? $f->valor_sistema);
    }

    /** Lo que ya va en notas crédito de esa factura (las que cuentan o pueden contar). */
    public static function enNotas(FacturaElectronica $f): float
    {
        return (float) NotaCreditoElectronica::where('factura_electronica_id', $f->id)
            ->whereIn('estado', NotaCreditoElectronica::VIGENTES)->sum('total');
    }

    /** Qué nota se propone para esa factura. */
    public static function propuesta(FacturaElectronica $f): array
    {
        $cancelada = $f->orden?->estado === 'cancelado';
        $enNotas = round(self::enNotas($f), 2);
        $maximo = round(max(0, (float) $f->total - $enNotas), 2);
        $bajo = round((float) $f->valor_sistema - self::valorDeHoy($f), 2);
        $pendiente = NotaCreditoElectronica::where('factura_electronica_id', $f->id)
            ->whereIn('estado', ['enviando', 'incierta'])->exists();

        $porque = match (true) {
            ! in_array($f->estado, ['emitida', 'pendiente_dian'], true) || ! $f->alegra_id
                => 'Solo se hace sobre una factura emitida desde el sistema (las hechas por fuera se corrigen en Alegra).',
            $pendiente => 'Hay una nota sin respuesta de Alegra: revísala allá antes de hacer otra.',
            $maximo < 1 => 'La factura ya está cubierta por notas crédito.',
            default => null,
        };

        return [
            'se_puede'  => $porque === null,
            'por_que_no'=> $porque,
            'cancelada' => $cancelada,
            'tipo'      => $cancelada && $enNotas < 1 ? 'VOID_ELECTRONIC_INVOICE' : 'PARTIALL_DEVOLUTION',
            'monto'     => $cancelada ? $maximo : round(min($maximo, max(0, $bajo)), 2),
            'maximo'    => $maximo,
            'en_notas'  => $enNotas,
            'motivo'    => $cancelada
                ? 'Orden ' . ($f->orden?->referencia ?? '') . ' cancelada.'
                : 'La orden ' . ($f->orden?->referencia ?? '') . ' bajó de valor después de facturar.',
            'tipos'     => NotaCreditoElectronica::TIPOS,
            'emite'     => ReglasFacturacion::emite(),
        ];
    }

    public function hacer(FacturaElectronica $f, string $tipo, float $monto, string $motivo, ?Usuario $usuario): NotaCreditoElectronica
    {
        $p = self::propuesta($f);
        if (! $p['se_puede']) throw new NoSePuedeFacturar($p['por_que_no'], 422);
        if (! isset(NotaCreditoElectronica::TIPOS[$tipo])) throw new NoSePuedeFacturar('Escoge el tipo de nota.', 422);
        $monto = round($monto, 2);
        if ($monto < 1 || $monto > $p['maximo'] + 0.01) {
            throw new NoSePuedeFacturar('El valor va entre $1 y $' . number_format($p['maximo'], 0, ',', '.') . ' (lo que falta de la factura).', 422);
        }
        $anula = $tipo === 'VOID_ELECTRONIC_INVOICE';
        if ($anula && ($p['en_notas'] >= 1 || abs($monto - (float) $f->total) > 0.01)) {
            throw new NoSePuedeFacturar('Anular es por toda la factura y sin otras notas. Para una parte, escoge devolución o rebaja.', 422);
        }

        $r = ReglasFacturacion::todo();
        $nota = DB::transaction(fn () => NotaCreditoElectronica::create([
            'factura_electronica_id' => $f->id, 'orden_id' => $f->orden_id, 'tipo' => $tipo, 'motivo' => trim($motivo),
            'total' => $monto, 'estado' => 'enviando', 'modo' => ReglasFacturacion::emite() ? 'emitir' : 'borrador',
            'usuario_id' => $usuario?->id,
        ]));

        $envio = [
            'date'                     => now('America/Bogota')->toDateString(),
            'client'                   => ['id' => $f->alegra_contacto_id],
            'items'                    => $anula ? $this->lineasDeLaFactura($f) : [$this->linea($f, $monto, $motivo, $r)],
            'invoices'                 => [['id' => $f->alegra_id, 'amount' => $monto]],
            'type'                     => $tipo,
            'creditNoteOperationType'  => 'REFERENCE_TO_ELECTRONIC_INVOICE',
            'observations'             => "[DECASA-NC-{$nota->id}] Factura " . ($f->numero ?: $f->alegra_id) . ' · ' . ($f->orden?->referencia ?? ''),
            'anotation'                => mb_substr(trim($motivo), 0, 480),
        ];
        if (! empty($r['numeracion_notas_credito'])) {
            $envio['numberTemplate'] = ['id' => $r['numeracion_notas_credito']];
        }
        if (ReglasFacturacion::emite()) {
            $envio['stamp'] = ['generateStamp' => true];
        }
        $nota->update(['envio' => $envio]);

        try {
            $res = $this->alegra->post('credit-notes', $envio);
        } catch (SinRespuestaDeAlegra $e) {
            $nota->update(['estado' => 'incierta', 'error' => $e->getMessage()
                . ' No se sabe si Alegra la creó: búscala en Alegra por "DECASA-NC-' . $nota->id . '" antes de hacer otra.']);
            return $nota->fresh();
        } catch (\Throwable $e) {
            Log::error('[nota-credito] error inesperado', ['nota' => $nota->id, 'error' => $e->getMessage()]);
            $nota->update(['estado' => 'error', 'error' => 'Error inesperado: ' . $e->getMessage()]);
            return $nota->fresh();
        }

        $json = is_array($res->json) ? $res->json : [];
        if (! $res->ok) {
            // Con generateStamp y un rechazo, Alegra la guarda abierta y devuelve el error con ella.
            $creada = EmitirFactura::facturaDentro($json) ?? (isset($json['creditNote']['id']) ? $json['creditNote'] : null);
            $nota->update(['estado' => $creada ? 'rechazada' : 'error', 'alegra_id' => $creada['id'] ?? null,
                           'respuesta' => $json, 'error' => $res->error ?? 'Alegra no la aceptó.']);
            return $nota->fresh();
        }

        $dian = EmitirFactura::estadoDian($json);
        $estado = match (true) {
            ! ReglasFacturacion::emite()                              => 'borrador_alegra',
            $dian && str_contains($dian, 'REJECTED')                  => 'rechazada',
            $dian && (str_contains($dian, 'WAITING') || $dian === 'PENDING') => 'pendiente_dian',
            default                                                   => 'emitida',
        };
        $nota->update([
            'estado'      => $estado,
            'alegra_id'   => isset($json['id']) ? (string) $json['id'] : null,
            'numero'      => EmitirFactura::numero($json),
            'cufe'        => $json['stamp']['cude'] ?? $json['stamp']['cufe'] ?? null,
            'estado_dian' => $dian,
            'respuesta'   => $json,
            'error'       => $estado === 'rechazada' ? 'La DIAN la rechazó: ' . ($json['stamp']['errors'][0] ?? 'revisa en Alegra') : null,
            'emitida_at'  => in_array($estado, ['emitida', 'pendiente_dian'], true) ? now() : null,
        ]);

        // Hecha de verdad: la diferencia de la factura queda resuelta por lo que cubre.
        if (in_array($estado, ['emitida', 'pendiente_dian'], true)) {
            $f->update([
                'valor_sistema'           => round(max(0, (float) $f->valor_sistema - $monto), 2),
                'diferencia_resuelta_at'  => now(),
                'diferencia_resuelta_por' => $usuario?->id,
                'diferencia_nota'         => 'Nota crédito ' . ($nota->numero ?: '#' . $nota->id) . ' por $' . number_format($monto, 0, ',', '.'),
            ]);
        }

        return $nota->fresh();
    }

    /** Anular: las mismas líneas que se facturaron. */
    private function lineasDeLaFactura(FacturaElectronica $f): array
    {
        $items = (array) (($f->envio ?? [])['items'] ?? []);
        if (! $items) throw new NoSePuedeFacturar('No se encontraron las líneas de la factura para anularla: hazla en Alegra.', 422);
        return array_values($items);
    }

    /** Una línea por el valor (con IVA), con el motivo como descripción. */
    private function linea(FacturaElectronica $f, float $monto, string $motivo, array $r): array
    {
        $items = (array) (($f->envio ?? [])['items'] ?? []);
        $primera = $items[0] ?? [];
        $llevaIva = ! empty($primera['tax']) && (float) $r['iva_pct'] > 0;
        $iva = $llevaIva ? (float) $r['iva_pct'] : 0.0;
        $linea = [
            'id'          => $primera['id'] ?? $r['item_producto_id'],
            'description' => mb_substr(trim($motivo), 0, 300),
            'price'       => round($monto / (1 + $iva / 100), (int) $r['decimales']),
            'quantity'    => 1,
        ];
        if ($llevaIva) $linea['tax'] = $primera['tax'];
        if (empty($linea['id'])) throw new NoSePuedeFacturar('Falta el producto genérico de Alegra en Ajustes.', 422);
        return $linea;
    }

    public static function fila(NotaCreditoElectronica $n): array
    {
        return [
            'id' => $n->id, 'tipo' => $n->tipo, 'tipo_nombre' => NotaCreditoElectronica::TIPOS[$n->tipo] ?? $n->tipo,
            'motivo' => $n->motivo, 'total' => (float) $n->total, 'estado' => $n->estado, 'modo' => $n->modo,
            'numero' => $n->numero, 'error' => $n->error, 'usuario' => $n->usuario?->nombre,
            'fecha' => $n->created_at?->toIso8601String(),
        ];
    }
}
