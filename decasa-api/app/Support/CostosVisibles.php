<?php

namespace App\Support;

use App\Models\ConsultaCosto;
use App\Models\Usuario;

/**
 * Quién ve lo que cuesta fabricar, y qué recibe quien no (S11, 2026-12-26).
 *
 * El módulo Costos es un permiso, pero el costo se escapaba por otros lados: el
 * cotizador de Nueva orden y el del chat le daban a cualquier vendedor los
 * materiales con su precio, la mano de obra y el costo (con un botón para vender
 * a ese precio), y una consulta respondida le mostraba el desglose y el % de
 * ganancia. Decisión del dueño: sin Costos se ve solo el precio de venta; los
 * supervisores lo siguen viendo todo.
 *
 * Se arma con lo que SÍ se manda, no quitando lo que no: un dato nuevo del
 * cotizador no se le escapa a nadie por olvido.
 */
final class CostosVisibles
{
    public static function ve(?Usuario $u): bool
    {
        return Permisos::tiene($u, 'costos.ver');
    }

    /** Lo que del cotizador (AgentService::calcularPrecioItem) recibe quien no ve costos. */
    public static function delCotizador(array $r): array
    {
        if (($r['ok'] ?? true) === false) {
            return ['ok' => false, 'error' => $r['error'] ?? 'No se pudo calcular. Agrega más detalles del trabajo.'];
        }

        $revisar = (bool) ($r['requiere_revision'] ?? false);
        $limpio  = array_intersect_key($r, array_flip(['ok', 'regla_venta', 'costo_es_del_cambio', 'por_unidad', 'cantidad']));

        return $limpio + [
            'ok'                    => true,
            've_costos'             => false,
            // Sin receta no hay precio que proponer: con un producto del catálogo
            // quedaría el de lista como si el cambio fuera gratis.
            'precio_sugerido_venta' => ($r['precio_fabricacion'] ?? 0) > 0 ? ($r['precio_sugerido_venta'] ?? 0) : 0,
            'requiere_revision'     => $revisar,
            // Los motivos de verdad comparan costos ("cuesta $X, la ficha dice $Y").
            'revision_motivos'      => $revisar ? ['El estimado se sale de lo normal para un mueble así.'] : [],
            'notas'                 => self::sinCifras((string) ($r['notas'] ?? '')),
        ];
    }

    /**
     * Deja la consulta como la puede ver esta persona. Quien la respondió ve lo que
     * él mismo escribió, tenga o no Costos hoy.
     */
    public static function enConsulta(ConsultaCosto $consulta, Usuario $u): ConsultaCosto
    {
        $ve = self::ve($u) || (int) $consulta->asignado_a_id === (int) $u->id;
        $consulta->setAttribute('ve_costos', $ve);

        if (! $ve && $consulta->relationLoaded('items')) {
            // Con "Precio manual" el costo base es igual al precio y no hay desglose:
            // se quita también, para que no se distinga una cosa de la otra.
            $consulta->items->each(fn ($i) => $i->makeHidden(['desglose', 'precio_base', 'margen_ganancia_pct', 'ficha_tecnica_id']));
        }

        return $consulta;
    }

    /** Las notas las escribe la IA y a veces pone un precio de material: esa línea no va. */
    private static function sinCifras(string $notas): string
    {
        $lineas = array_filter(explode("\n", $notas), fn ($l) => ! preg_match('/\$\s*\d|\d\s*(pesos|cop)\b/iu', $l));

        return trim(implode("\n", $lineas));
    }
}
