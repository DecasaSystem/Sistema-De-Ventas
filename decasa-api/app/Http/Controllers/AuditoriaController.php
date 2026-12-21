<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Services\RangoFechas;
use App\Support\Esquema;
use App\Support\RangoDeUsuarios;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bitácora de auditoría (Gestión → Auditoría): quién creó, cambió o borró
 * qué, con los valores de antes y de después. Solo lectura.
 *
 * La ve el super admin. Si todavía nadie es super admin (recién subido, antes
 * de correr `usuarios:super-admin`), la ven los supervisores, igual que otras
 * funciones del super admin: sin eso nadie podría verla.
 */
class AuditoriaController extends Controller
{
    /** Lo que se puede filtrar, con el nombre que entiende la gente. */
    public const MODELOS = [
        'Orden'                  => 'Órdenes',
        'OrdenItem'              => 'Productos de una orden',
        'Pago'                   => 'Pagos',
        'Cliente'                => 'Clientes',
        'Producto'               => 'Productos (catálogo)',
        'ProductoVariante'       => 'Variantes',
        'ProductoVarianteConfig' => 'Versiones / medidas',
        'Promocion'              => 'Promociones',
        'Material'               => 'Materiales',
        'Usuario'                => 'Trabajadores',
        'Rol'                    => 'Roles',
        'Tienda'                 => 'Tiendas',
        'MetaTienda'             => 'Metas de tienda',
        'Gasto'                  => 'Gastos',
        'NominaSueldo'           => 'Sueldos',
        'NominaPago'             => 'Pagos de nómina',
        'CajaMovimiento'         => 'Movimientos de caja',
    ];

    public function index(Request $request): JsonResponse
    {
        if (! self::puedeVer($request->user())) {
            return response()->json(['message' => 'La bitácora de auditoría es del super admin.'], 403);
        }
        if (! Esquema::tabla('auditoria')) {
            return response()->json(['data' => [], 'hay_mas' => false, 'modelos' => self::MODELOS]);
        }

        $request->validate([
            'modelo'      => 'nullable|string|max:60',
            'registro_id' => 'nullable|integer|min:1',
            'usuario_id'  => 'nullable|integer|min:1',
            'accion'      => 'nullable|in:creado,actualizado,eliminado',
            'desde'       => 'nullable|date',
            'hasta'       => 'nullable|date',
            'campo'       => 'nullable|string|max:60',
            'antes_de'    => 'nullable|integer|min:1',
        ]);

        $q = Auditoria::query()->orderByDesc('id');

        if ($m = $request->input('modelo')) {
            $q->where('modelo', $m);
        }
        if ($id = $request->integer('registro_id')) {
            $q->where('registro_id', $id);
        }
        if ($u = $request->integer('usuario_id')) {
            $q->where('usuario_id', $u);
        }
        if ($a = $request->input('accion')) {
            $q->where('accion', $a);
        }
        if ($request->filled('desde') || $request->filled('hasta')) {
            [$desde, $hasta] = RangoFechas::utc(
                $request->input('desde', '2000-01-01'),
                $request->input('hasta', RangoFechas::hoyTexto())
            );
            $q->whereBetween('created_at', [$desde, $hasta]);
        }
        if ($campo = $request->input('campo')) {
            // El nombre del campo va entre comillas dentro del JSON de cambios.
            $q->where('cambios', 'like', '%"' . addcslashes($campo, '%_\\"') . '"%');
        }
        // Paginación por cursor ("Ver más"): estable aunque entren renglones nuevos.
        if ($antes = $request->integer('antes_de')) {
            $q->where('id', '<', $antes);
        }

        $porPagina = 50;
        $filas = $q->limit($porPagina + 1)->get();
        $hayMas = $filas->count() > $porPagina;

        return response()->json([
            'data'    => $filas->take($porPagina)->map(fn (Auditoria $a) => [
                'id'             => $a->id,
                'modelo'         => $a->modelo,
                'modelo_nombre'  => self::MODELOS[$a->modelo] ?? $a->modelo,
                'registro_id'    => $a->registro_id,
                'accion'         => $a->accion,
                'cambios'        => $a->cambios ?? [],
                'usuario_id'     => $a->usuario_id,
                'usuario_nombre' => $a->usuario_nombre,
                'origen'         => $a->origen,
                'ruta'           => $a->ruta,
                'ip'             => $a->ip,
                'fecha'          => $a->created_at?->toIso8601String(),
            ])->values(),
            'hay_mas' => $hayMas,
            'modelos' => self::MODELOS,
        ]);
    }

    public static function puedeVer($usuario): bool
    {
        if (! $usuario) return false;
        if (RangoDeUsuarios::esSuperAdmin($usuario)) return true;

        return $usuario->rol === 'supervisor' && RangoDeUsuarios::superAdmins()->isEmpty();
    }
}
