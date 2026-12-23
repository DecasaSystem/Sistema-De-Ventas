<?php

namespace App\Jobs;

use App\Models\Orden;
use App\Services\NotificacionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Avisa al asesor de las cotizaciones que están por vencer o que ya vencieron
 * sin respuesta del cliente.
 *
 * No marca nada en base de datos: "vencida" se calcula comparando la fecha, así
 * que la cotización ya se muestra vencida aunque este job no llegue a correr.
 * Esto es solo el recordatorio para que el vendedor haga seguimiento.
 *
 * Solo le llega a quien hizo la cotización (`vendedor_id`). Sin vendedor no se
 * avisa: NotificacionService::crear sin usuario se lo manda a TODOS los
 * supervisores, y así les llegaban recordatorios de cotizaciones ajenas
 * (dueño, 2026-11-04: "es solo para las personas que las crearon").
 */
class AvisarCotizacionesPorVencer implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** Días de antelación con los que se avisa. */
    private const DIAS_AVISO = 3;

    /** En lote: a quien escogió el resumen del día le llega uno con la lista (NotificacionService::agrupando). */
    public function handle(): void
    {
        NotificacionService::agrupando(fn () => $this->avisar());
    }

    private function avisar(): void
    {
        $hoy   = now()->startOfDay();
        $techo = $hoy->copy()->addDays(self::DIAS_AVISO)->toDateString();

        // ── 1. Por vencer en los próximos días ───────────────────────────────
        $porVencer = Orden::cotizaciones()
            ->whereIn('cotizacion_estado', ['abierta', 'enviada'])
            ->whereNotNull('vendedor_id')
            ->whereNotNull('cotizacion_valida_hasta')
            ->whereDate('cotizacion_valida_hasta', '>=', $hoy->toDateString())
            ->whereDate('cotizacion_valida_hasta', '<=', $techo)
            ->with('cliente:id,nombre')
            ->get();

        foreach ($porVencer as $cot) {
            // (int): en Carbon 3 diffInDays devuelve float, y 0.0 === 0 es
            // falso ("vence en 0 día(s)" en vez de "vence hoy").
            $dias = (int) $hoy->diffInDays(\Carbon\Carbon::parse($cot->cotizacion_valida_hasta)->startOfDay());

            NotificacionService::crear(
                'cotizacion_por_vencer',
                'Cotización por vencer',
                "{$cot->cotizacion_ref} — {$cot->contacto_display}: "
                    . ($dias === 0 ? 'vence hoy' : "vence en {$dias} día(s)"),
                ['orden_id' => $cot->id, 'cotizacion_id' => $cot->id, 'orden_ref' => $cot->cotizacion_ref, 'cliente' => $cot->contacto_display, 'fecha' => (string) $cot->cotizacion_valida_hasta],
                $cot->vendedor_id,
            );
        }

        // ── 2. Vencidas ayer: un solo aviso, no todos los días ───────────────
        $vencidas = Orden::cotizaciones()
            ->whereIn('cotizacion_estado', ['abierta', 'enviada'])
            ->whereNotNull('vendedor_id')
            ->whereDate('cotizacion_valida_hasta', '=', $hoy->copy()->subDay()->toDateString())
            ->with('cliente:id,nombre')
            ->get();

        foreach ($vencidas as $cot) {
            NotificacionService::crear(
                'cotizacion_vencida',
                'Cotización vencida',
                "{$cot->cotizacion_ref} — {$cot->contacto_display}: venció sin venderse. "
                    . 'Ábrela y di si se perdió y por qué, o renueva los precios.',
                ['orden_id' => $cot->id, 'cotizacion_id' => $cot->id, 'orden_ref' => $cot->cotizacion_ref, 'cliente' => $cot->contacto_display, 'fecha' => (string) $cot->cotizacion_valida_hasta],
                $cot->vendedor_id,
            );
        }
    }
}
