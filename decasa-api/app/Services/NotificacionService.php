<?php

namespace App\Services;

use App\Events\NuevaNotificacion;
use App\Jobs\EnviarPush;
use App\Models\Notificacion;
use App\Models\Usuario;
use App\Support\TiposNotificacion;

class NotificacionService
{
    /**
     * Avisos guardados mientras corre una tarea de la mañana, para quien los
     * quiere en un resumen: [usuarioId => [claveResumible => [item, …]]].
     * Null = no se está agrupando (todo sale en el momento, como siempre).
     */
    private static ?array $lote = null;

    /** Cuántas cosas como máximo trae la lista de un resumen. */
    public const MAX_ITEMS_RESUMEN = 200;

    /**
     * Si la persona apagó ese grupo de avisos (Trabajadores → Notificaciones,
     * ver TiposNotificacion), no se crea ni le llega al celular: devuelve null.
     * Nadie usa lo que devuelve; es solo para quien lo necesite.
     *
     * `soloEnResumen`: va en la lista del resumen de quien lo escogió así, y a
     * los demás no les llega (lo viejo que uno por uno sería ruido: ver
     * TiposNotificacion::RESUMIBLES, `completo`).
     */
    public static function crear(
        string $tipo,
        string $titulo,
        string $mensaje,
        array  $datos = [],
        ?int   $usuarioId = null,
        bool   $urgente = false,
        bool   $soloEnResumen = false,
    ): ?Notificacion {
        // Módulo apagado en Gestión: sus avisos no salen (ver Modulo::estaApagado).
        $modulo = TiposNotificacion::moduloDe($tipo);
        if ($modulo && \App\Models\Modulo::estaApagado($modulo)) return null;

        if ($usuarioId === null) {
            $supervisores = Usuario::where('rol', 'supervisor')
                ->where('activo', true)
                ->get();

            $last = null;
            foreach ($supervisores as $sup) {
                if (TiposNotificacion::estaApagado($sup->id, $tipo)) continue;
                $last = self::entregar($tipo, $titulo, $mensaje, $datos, $sup->id, $urgente, $soloEnResumen) ?? $last;
            }
            // Sin supervisores activos se guarda sin dueño (como siempre). Si
            // los hay y todos lo apagaron, no se guarda: lo pidieron así.
            if ($supervisores->isEmpty() && ! $soloEnResumen) {
                return self::crearParaUsuario($tipo, $titulo, $mensaje, $datos, null, $urgente);
            }
            return $last;
        }

        if (TiposNotificacion::estaApagado($usuarioId, $tipo)) return null;

        return self::entregar($tipo, $titulo, $mensaje, $datos, $usuarioId, $urgente, $soloEnResumen);
    }

    /**
     * Junta los avisos que se manden dentro de `$fn` y, al terminar, a quien
     * escogió "resumen" le manda UNO por tipo con la lista adentro. A los
     * demás les llegan uno por uno en el momento, como siempre.
     *
     * Lo usan las tareas de la mañana (atrasados, entregas de hoy, rutas,
     * cotizaciones, citas). Pedido del usuario, 2026-12-03.
     */
    public static function agrupando(callable $fn): mixed
    {
        $afuera = self::$lote;
        self::$lote = [];
        try {
            return $fn();
        } finally {
            $lote = self::$lote;
            self::$lote = $afuera;
            self::mandarResumenes($lote ?? []);
        }
    }

    private static function entregar(
        string $tipo, string $titulo, string $mensaje, array $datos, int $usuarioId, bool $urgente, bool $soloEnResumen,
    ): ?Notificacion {
        if (self::$lote !== null && TiposNotificacion::vaEnResumen($usuarioId, $tipo)) {
            self::$lote[$usuarioId][TiposNotificacion::resumibleDe($tipo)][] = [
                'tipo'    => $tipo,
                'titulo'  => $titulo,
                'mensaje' => $mensaje,
                'datos'   => $datos,
                'urgente' => $urgente,
            ];
            return null;
        }
        if ($soloEnResumen) return null;

        return self::crearParaUsuario($tipo, $titulo, $mensaje, $datos, $usuarioId, $urgente);
    }

    private static function mandarResumenes(array $lote): void
    {
        foreach ($lote as $usuarioId => $porClave) {
            foreach ($porClave as $clave => $items) {
                try {
                    self::mandarResumen((int) $usuarioId, $clave, $items);
                } catch (\Throwable $e) {
                    // Un resumen que falla no puede dejar sin el suyo a los demás.
                    \Log::warning("No se pudo mandar el resumen {$clave} al usuario {$usuarioId}", ['error' => $e->getMessage()]);
                }
            }
        }
    }

    private static function mandarResumen(int $usuarioId, string $clave, array $items): void
    {
        // Lo mismo dos veces no: a un supervisor que también vendió la orden
        // le llega el "Producción retrasada" y el "Tu pedido está atrasado".
        $vistos = [];
        $items = array_values(array_filter($items, function ($it) use (&$vistos) {
            $d = $it['datos'];
            $llave = implode('|', [
                $d['produccion_id'] ?? '', $d['orden_item_id'] ?? '', $d['despacho_id'] ?? '',
                $d['cotizacion_id'] ?? '', $d['cita_id'] ?? '', $d['visita_id'] ?? '',
                $d['orden_id'] ?? '', $d['dias_restantes'] ?? '',
            ]);
            if ($llave === '|||||||') $llave = $it['tipo'] . '|' . $it['titulo'] . '|' . $it['mensaje'];
            if (isset($vistos[$llave])) return false;
            return $vistos[$llave] = true;
        }));
        if (! $items) return;

        // Una sola cosa: se manda como siempre, con todo su detalle.
        if (count($items) === 1) {
            $it = $items[0];
            self::crearParaUsuario($it['tipo'], $it['titulo'], $it['mensaje'], $it['datos'], $usuarioId, $it['urgente']);
            return;
        }

        $r = TiposNotificacion::RESUMIBLES[$clave];
        $n = $r['cuenta'] === 'ordenes'
            ? collect($items)->map(fn ($it, $i) => $it['datos']['orden_id'] ?? "i{$i}")->unique()->count()
            : count($items);
        $titulo = $n === 1 ? $r['titulo'][0] : sprintf($r['titulo'][1], $n);

        // En el celular se ve el mensaje: corto. Por órdenes, de quiénes son
        // ("4 productos: Ana Gómez, Carlos Ruiz y 1 más"); si no, las dos
        // primeras y cuántas más.
        $clientes = collect($items)->pluck('datos.cliente')->filter()->unique()->values();
        if ($r['cuenta'] === 'ordenes' && $clientes->isNotEmpty()) {
            $mas = $clientes->count() - 2;
            $mensaje = count($items) . ' ' . (count($items) === 1 ? 'producto' : 'productos') . ': '
                . $clientes->take(2)->implode(', ') . ($mas > 0 ? " y {$mas} más" : '')
                . '. Toca para ver la lista.';
        } else {
            $muestra = array_map(fn ($it) => $it['mensaje'], array_slice($items, 0, 2));
            $mas     = count($items) - count($muestra);
            $mensaje = implode(' · ', $muestra) . ($mas > 0 ? " · y {$mas} más" : '');
        }
        $mensaje = \Illuminate\Support\Str::limit($mensaje, 400);

        $lista = array_map(fn ($it) => [
            'tipo'    => $it['tipo'],
            'titulo'  => $it['titulo'],
            'mensaje' => $it['mensaje'],
            'datos'   => $it['datos'] ?: null,
        ], array_slice($items, 0, self::MAX_ITEMS_RESUMEN));

        self::crearParaUsuario(
            $items[0]['tipo'],
            $titulo,
            $mensaje,
            ['resumen' => $clave, 'total' => count($items), 'items' => $lista],
            $usuarioId,
            collect($items)->contains(fn ($it) => $it['urgente']),
        );
    }

    private static function crearParaUsuario(
        string $tipo,
        string $titulo,
        string $mensaje,
        array  $datos,
        ?int   $usuarioId,
        bool   $urgente = false,
    ): Notificacion {
        // Además de lo que el código ya manda urgente, lo que la persona
        // escogió que le llegue así (Perfil o Trabajadores). Solo agrega.
        if (! $urgente && $usuarioId && TiposNotificacion::esUrgente($usuarioId, $tipo)) {
            $urgente = true;
        }

        $n = Notificacion::create([
            'usuario_id' => $usuarioId,
            'tipo'       => $tipo,
            'titulo'     => $titulo,
            'mensaje'    => $mensaje,
            'urgente'    => $urgente,
            'datos'      => $datos ?: null,
        ]);

        try {
            event(new NuevaNotificacion($n));
        } catch (\Throwable) {
            // Reverb offline — notificación guardada en BD, broadcast ignorado
        }

        if ($usuarioId) {
            try {
                // A la cola: hablar con el servidor de push es una petición
                // HTTP por cada teléfono, y hacerla aquí dejaba esperando a
                // quien acaba de pulsar el botón. Lo que le importa a él ya
                // está guardado; el aviso sale detrás.
                // La urgente se queda en la pantalla del celular hasta que la
                // toquen o la quiten (requireInteraction en sw.js).
                EnviarPush::dispatch($usuarioId, $titulo, $mensaje, self::datosLivianos($n), $tipo, $urgente);
            } catch (\Throwable $e) {
                \Log::warning("No se pudo encolar el push para el usuario {$usuarioId}", [
                    'tipo'  => $tipo,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $n;
    }

    /**
     * Los datos de un aviso sin la lista del resumen. El push del celular no
     * aguanta más de ~4 KB y el tiempo real tampoco es para listas largas: la
     * lista se pide al abrirla (GET /notificaciones/{id}).
     */
    public static function datosLivianos(Notificacion $n): array
    {
        $datos = $n->datos ?? [];
        if (! isset($datos['items'])) return $datos;
        unset($datos['items']);
        return $datos + ['items_aparte' => true, 'notificacion_id' => $n->id];
    }
}
