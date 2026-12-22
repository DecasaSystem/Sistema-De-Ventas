<?php

namespace App\Http\Controllers;

use App\Services\Precios\MotorDePrecios;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/precios/cotizar — el precio de una venta hecho por el servidor
 * (MotorDePrecios). Solo calcula: no guarda nada, no aparta nada.
 *
 * Testigo (2026-12-22): mientras Nueva orden siga haciendo su propia cuenta,
 * manda también lo que le dio (`pantalla`) y aquí se compara. Si no da lo
 * mismo, queda en el log con `[precio-testigo]` y todo el detalle; nadie ve
 * nada distinto. Cuando el log lleve semanas limpio, la pantalla puede dejar
 * de calcular y usar lo que dice el motor.
 */
class PrecioController extends Controller
{
    public function cotizar(Request $request)
    {
        $data = $request->validate([
            'tienda_id'                    => 'required|integer',
            'items'                        => 'required|array|min:1|max:100',
            'items.*.producto_id'          => 'nullable|integer',
            'items.*.cantidad'             => 'required|numeric|min:0|max:100000',
            'items.*.config_ids'           => 'nullable|array|max:10',
            'items.*.config_ids.*'         => 'integer',
            'items.*.variante_id'          => 'nullable|integer',
            'items.*.por_juego'            => 'nullable|boolean',
            'items.*.fabricar'             => 'nullable|boolean',
            'items.*.personalizado'        => 'nullable|boolean',
            'items.*.restauracion'         => 'nullable|boolean',
            'items.*.regalo'               => 'nullable|boolean',
            'items.*.cotizar_precio'       => 'nullable|boolean',
            'items.*.sin_promo'            => 'nullable|boolean',
            'items.*.tienda_origen_id'     => 'nullable|integer',
            // La promoción con que se pactó un precio guardado (con sin_promo).
            'items.*.promocion_id'         => 'nullable|integer',
            'items.*.precio'               => 'nullable|numeric|min:0',
            'items.*.descuento'            => 'nullable|array',
            'items.*.descuento.modo'       => 'nullable|in:monto,pct',
            'items.*.descuento.valor'      => 'nullable|numeric|min:0',
            'descuento'                    => 'nullable|array',
            'descuento.modo'               => 'nullable|in:monto,pct',
            'descuento.valor'              => 'nullable|numeric|min:0',
            'descuento_condicionado'       => 'nullable|array',
            'descuento_condicionado.modo'  => 'nullable|in:monto,pct',
            'descuento_condicionado.valor' => 'nullable|numeric|min:0',
            'anticipo'                     => 'nullable|array',
            'anticipo.monto'               => 'nullable|numeric|min:0',
            'anticipo.medios'              => 'nullable|array|max:4',
            'anticipo.medios.*'            => 'string|in:efectivo,transferencia,tarjeta,addi,otro',
            'borrador'                     => 'nullable|boolean',
            'costo_envio'                  => 'nullable|numeric|min:0',
            'pantalla'                     => 'nullable|array',
            'pantalla.total'               => 'nullable|numeric',
            'pantalla.precios'             => 'nullable|array|max:100',
            'pantalla.precios.*'           => 'nullable|numeric',
            'pantalla.donde'               => 'nullable|string|max:40',
        ]);

        $cuenta = (new MotorDePrecios())->cotizar($data);

        if (isset($data['pantalla'])) {
            $diferencias = self::diferencias($cuenta, $data['pantalla']);
            $cuenta['coincide'] = $diferencias === [];
            if ($diferencias) {
                Log::warning('[precio-testigo] La pantalla y el motor no dan lo mismo', [
                    'donde'       => $data['pantalla']['donde'] ?? null,
                    'usuario_id'  => $request->user()?->id,
                    'tienda_id'   => $data['tienda_id'],
                    'diferencias' => $diferencias,
                    'entrada'     => collect($data)->except('pantalla')->all(),
                ]);
            }
        }

        return response()->json($cuenta);
    }

    /** Lo que no cuadra entre la cuenta del motor y la de la pantalla (medio peso de tolerancia). */
    public static function diferencias(array $cuenta, array $pantalla): array
    {
        $dif = [];
        if (isset($pantalla['total']) && abs((float) $pantalla['total'] - $cuenta['totales']['total']) > 0.5) {
            $dif['total'] = ['pantalla' => (float) $pantalla['total'], 'motor' => $cuenta['totales']['total']];
        }
        foreach ($pantalla['precios'] ?? [] as $i => $precio) {
            $motor = $cuenta['lineas'][$i] ?? null;
            if ($precio === null || ! $motor || $motor['cotizar_precio']) continue;
            if (abs((float) $precio - $motor['precio']) > 0.5) {
                $dif['lineas'][$i] = ['pantalla' => (float) $precio, 'motor' => $motor['precio'], 'avisos' => $motor['avisos']];
            }
        }

        return $dif;
    }
}
