<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\ClienteRed;
use App\Models\Orden;
use App\Models\Prefabricado;
use App\Models\Producto;
use App\Models\Usuario;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Los nombres que sugiere cada buscador mientras se escribe (2026-12-24).
 *
 * Se mandan todos de una vez y la app los filtra en el aparato
 * (`utils/nombresBuscador.js`): una petición al tocar el buscador y ninguna por
 * letra. Con la base a ~200 ms por consulta, preguntar en cada letra llegaba
 * siempre tarde.
 *
 * Solo nombres (y la categoría de un producto): nunca precios, celulares ni
 * cédulas. Cada fuente lleva la misma regla de su lista: a nadie se le sugiere
 * algo que no podría encontrar ahí.
 */
class BuscadorController extends Controller
{
    /** Tope por si un día hay muchísimos: primero lo más reciente. */
    private const TOPE = 8000;

    /** GET /api/buscador/{fuente} → [[nombre, detalle?], …] */
    public function nombres(Request $request, string $fuente)
    {
        $usuario = $request->user();

        $filas = match ($fuente) {
            'ordenes'        => $this->ordenes($usuario),
            'clientes'       => $this->clientes($usuario),
            'productos'      => $this->productos(false),
            'reserva'        => $this->productos(true),
            'prefabricados'  => $this->prefabricados($usuario),
            'produccion'     => $this->produccion($usuario),
            'cotizaciones'   => $this->cotizaciones($usuario),
            'usuarios'       => $this->usuarios($usuario),
            'clientes-redes' => $this->clientesRedes($usuario),
            'eliminadas'     => $this->eliminadas($usuario),
            default          => abort(404),
        };

        return response()->json(
            collect($filas)
                ->map(fn ($f) => is_array($f) ? $f : [$f])
                ->map(fn ($f) => [trim((string) $f[0]), ...(empty($f[1]) ? [] : [$f[1]])])
                ->filter(fn ($f) => $f[0] !== '')
                ->unique(fn ($f) => mb_strtolower($f[0]))
                ->values()
        );
    }

    private function exigir(bool $puede): void
    {
        abort_unless($puede, 403, 'No autorizado.');
    }

    private function ordenes(Usuario $u)
    {
        $this->exigir($u->tienePermiso('acceso_ordenes'));

        // Las mismas de la lista: a un vendedor no se le sugieren clientes ajenos.
        return $this->clientesDe(Orden::query()->enSuModulo($u)->where('estado', '!=', 'cotizacion'));
    }

    private function clientesDe($ordenes)
    {
        return Cliente::query()
            ->whereIn('id', $ordenes->whereNotNull('cliente_id')->select('cliente_id'))
            ->orderByDesc('id')->limit(self::TOPE)->pluck('nombre');
    }

    private function clientes(Usuario $u)
    {
        $this->exigir(collect(['acceso_clientes', 'acceso_nueva_orden', 'acceso_cotizaciones'])
            ->contains(fn ($p) => $u->tienePermiso($p)));

        return Cliente::query()->orderByDesc('id')->limit(self::TOPE)->pluck('nombre');
    }

    private function productos(bool $porCompletar)
    {
        // En la fábrica también están los que faltan por completar (apagados).
        return Producto::query()
            ->where(fn ($q) => $porCompletar && Esquema::columna('productos', 'por_completar')
                ? $q->where('activo', true)->orWhere('por_completar', true)
                : $q->where('activo', true))
            ->orderBy('nombre')->limit(self::TOPE)
            ->get(['nombre', 'categoria'])
            ->map(fn ($p) => [$p->nombre, $p->categoria]);
    }

    private function prefabricados(Usuario $u)
    {
        $this->exigir($u->vePrefabricados());

        return $this->productos(true)->concat(
            Prefabricado::where('activo', true)->whereDoesntHave('productos')->pluck('nombre')->map(fn ($n) => [$n])
        );
    }

    private function produccion(Usuario $u)
    {
        // La misma puerta de ProduccionController::index.
        $this->exigir($u->soloVeSusOrdenes() || $u->veProduccion());
        $suyas = $u->soloVeSusOrdenes() ? Orden::query()->visiblesPara($u)->select('id') : null;

        $piezas = DB::table('produccion as p')
            ->join('orden_items as i', 'i.id', '=', 'p.orden_item_id')
            ->when($suyas, fn ($q) => $q->whereIn('i.orden_id', $suyas));

        $clientes = (clone $piezas)
            ->join('ordenes as o', 'o.id', '=', 'i.orden_id')
            ->leftJoin('clientes as c', 'c.id', '=', 'o.cliente_id')
            // Sin cliente registrado, el nombre es el del contacto.
            ->selectRaw('DISTINCT COALESCE(c.nombre, o.contacto_nombre) AS nombre')
            ->limit(self::TOPE)->pluck('nombre');
        $productos = (clone $piezas)
            ->join('productos as x', 'x.id', '=', 'i.producto_id')
            ->distinct()->get(['x.nombre', 'x.categoria']);
        // Un diseño especial no está en el catálogo: su nombre va en el renglón.
        $productos = $productos->concat((clone $piezas)
            ->whereNull('i.producto_id')->whereNotNull('i.nombre_custom')
            ->selectRaw("DISTINCT i.nombre_custom AS nombre, 'Diseño especial' AS categoria")
            ->limit(self::TOPE)->get());
        // Lo que se hace para la Reserva no tiene orden: el producto va en la pieza.
        if (! $suyas) {
            $productos = $productos->concat(DB::table('produccion as p')
                ->join('productos as x', 'x.id', '=', 'p.producto_id')
                ->distinct()->get(['x.nombre', 'x.categoria']));
        }

        return $productos->map(fn ($p) => [$p->nombre, $p->categoria])->concat($clientes->map(fn ($n) => [$n, 'Cliente']));
    }

    private function cotizaciones(Usuario $u)
    {
        $this->exigir($u->tienePermiso('acceso_cotizaciones'));

        // Sin cliente registrado, el nombre es el del contacto.
        $suyas = fn () => Orden::cotizacionesQueVe($u, true);

        return $this->clientesDe($suyas())->concat(
            $suyas()->whereNull('cliente_id')->whereNotNull('contacto_nombre')
                ->orderByDesc('id')->limit(self::TOPE)->pluck('contacto_nombre')
        );
    }

    private function usuarios(Usuario $u)
    {
        $this->exigir($u->rol === 'supervisor');

        return Usuario::query()->orderBy('nombre')->pluck('nombre');
    }

    private function clientesRedes(Usuario $u)
    {
        $this->exigir($u->rol === 'supervisor' || $u->tienePermiso('acceso_redes'));

        return ClienteRed::visiblesPara($u)->orderByDesc('id')->limit(self::TOPE)->pluck('nombre');
    }

    private function eliminadas(Usuario $u)
    {
        $this->exigir($u->rol === 'supervisor');

        return DB::table('ordenes_eliminadas')->orderByDesc('id')->limit(self::TOPE)->pluck('cliente_nombre');
    }
}
