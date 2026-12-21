<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\ConsumoTelas;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventarioTelaController extends Controller
{
    public function index(Request $request)
    {
        $search    = $request->query('search');
        $proveedor = $request->query('proveedor');

        $query = DB::table('catalogo_telas')->where('activo', true);

        if ($search) {
            $term = '%' . mb_strtolower($search) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(tipo) LIKE ?', [$term])
                  ->orWhereRaw('LOWER(color) LIKE ?', [$term])
                  ->orWhereRaw('LOWER(marca) LIKE ?', [$term])
                  ->orWhereRaw('LOWER(COALESCE(referencia,"")) LIKE ?', [$term])
                  ->orWhereRaw('LOWER(COALESCE(textura,"")) LIKE ?', [$term]);
            });
        }
        if ($proveedor) {
            $query->where('marca', $proveedor);
        }

        $telas = $query->orderBy('marca')->orderBy('tipo')->orderBy('color')
            ->get(['id', 'marca', 'tipo', 'color', 'referencia', 'textura', 'foto_url', 'metros_disponibles', 'metros_reservados'])
            ->map(fn ($t) => $this->format($t));

        return response()->json($telas);
    }

    public function proveedores()
    {
        $marcas = DB::table('catalogo_telas')
            ->where('activo', true)
            ->distinct()
            ->orderBy('marca')
            ->pluck('marca');

        return response()->json($marcas);
    }

    public function validar(Request $request)
    {
        $marca = $request->query('marca');
        $tipo  = $request->query('tipo');
        $color = $request->query('color');

        if (!$marca || !$tipo || !$color) {
            return response()->json(['disponible' => false, 'metros' => 0]);
        }

        // `tipo` es el nombre de venta que eligió la orden ("LAYLA 01 CRUDO");
        // la misma búsqueda que usa el taller al apartar (ver ConsumoTelas).
        $cat = \App\Models\CatalogoTela::porNombreVenta($marca, $tipo, $color);

        if (!$cat) {
            return response()->json(['disponible' => false, 'metros' => 0, 'mensaje' => 'Tela no encontrada en catálogo.']);
        }

        $libres = round((float) $cat->metros_disponibles - (float) $cat->metros_reservados, 2);

        // Si se dice qué producto se va a fabricar (y cuántos), se responde
        // también cuánta tela necesita y si alcanza. Solo con el descuento
        // automático encendido y el consumo del producto cargado; si no,
        // `metros_necesarios` va en null y la pantalla se queda con la
        // comprobación de siempre (que haya algo).
        $necesarios = null;
        $productoId = (int) $request->query('producto_id');
        if ($productoId && ConsumoTelas::activo()) {
            $porUnidad = ConsumoTelas::consumoDe($productoId, (int) $request->query('config_id') ?: null);
            if ($porUnidad !== null) {
                $necesarios = round($porUnidad * max(1, (int) $request->query('cantidad', 1)), 2);
            }
        }

        return response()->json([
            'disponible'        => $libres > 0,
            'metros'            => $libres,
            'referencia'        => "{$cat->marca} · {$cat->nombre_venta} · {$cat->color}",
            'metros_necesarios' => $necesarios,
            'suficiente'        => $necesarios === null || $necesarios <= $libres + 0.005,
        ]);
    }

    public function recargar(Request $request)
    {
        $usuario = $request->user();
        // Por permiso, no por rol (fase 5): quien tenga "recargar telas".
        $puedeRecargar = $usuario->recarga_telas || $usuario->rol === 'supervisor';

        if (!$puedeRecargar) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'id'     => 'required|integer|min:1',
            'metros' => 'required|numeric|min:0.01',
            'nota'   => 'nullable|string|max:255',
        ]);

        $cat = DB::table('catalogo_telas')->where('id', $data['id'])->where('activo', true)->first();
        if (!$cat) {
            return response()->json(['message' => 'Tela no encontrada.'], 404);
        }

        // Por el modelo (no DB::table): así la recarga queda en el kardex.
        \App\Models\CatalogoTela::where('id', $data['id'])
            ->increment('metros_disponibles', round((float) $data['metros'], 2));

        $cat    = DB::table('catalogo_telas')->where('id', $data['id'])->first();
        $nombre = "{$cat->marca} · " . \App\Models\CatalogoTela::nombreVenta($cat->tipo, $cat->referencia) . " · {$cat->color}";

        // Por permiso, no por oficio: otra empresa no tiene "costureros".
        $costureros = Usuario::where('acceso_telas', true)->where('activo', true)->pluck('id');
        foreach ($costureros as $uid) {
            NotificacionService::crear(
                'tela_recargada',
                'Tela recargada',
                "Se agregaron {$data['metros']} m de {$nombre}." . (!empty($data['nota']) ? " Nota: {$data['nota']}" : ''),
                ['catalogo_id' => $cat->id, 'nombre' => $nombre],
                $uid
            );
        }

        return response()->json($this->format($cat));
    }

    public function descontar(Request $request)
    {
        $data = $request->validate([
            'id'     => 'required|integer|min:1',
            'metros' => 'required|numeric|min:0.01',
            'nota'   => 'nullable|string|max:255',
        ]);

        $cat = DB::table('catalogo_telas')->where('id', $data['id'])->where('activo', true)->first();
        if (!$cat) {
            return response()->json(['message' => 'Tela no encontrada.'], 404);
        }

        $libres = round((float) $cat->metros_disponibles - (float) $cat->metros_reservados, 2);
        if ($data['metros'] > $libres) {
            return response()->json(['message' => "Solo hay {$libres} m disponibles de esta tela."], 422);
        }

        \App\Models\CatalogoTela::where('id', $data['id'])
            ->decrement('metros_disponibles', $data['metros']);

        $cat = DB::table('catalogo_telas')->where('id', $data['id'])->first();

        return response()->json($this->format($cat));
    }

    private function format(object $t): array
    {
        return [
            'id'                 => $t->id,
            'marca'              => $t->marca,
            'tipo'               => $t->tipo,
            // Como se elige en la orden: el nombre con la referencia si hace falta
            // para distinguirla ("LAYLA 01 CRUDO"). Ver CatalogoTela::nombreVenta.
            'nombre_venta'       => \App\Models\CatalogoTela::nombreVenta($t->tipo, $t->referencia ?? null),
            'color'              => $t->color,
            'referencia'         => $t->referencia ?? null,
            'textura'            => $t->textura ?? null,
            'foto_url'           => $t->foto_url ?? null,
            'metros_disponibles' => (float) $t->metros_disponibles,
            'metros_reservados'  => (float) $t->metros_reservados,
            'metros_libres'      => round((float) $t->metros_disponibles - (float) $t->metros_reservados, 2),
        ];
    }
}
