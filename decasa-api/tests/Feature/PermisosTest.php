<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\ModulosDeVenta;
use App\Support\Permisos;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La tabla de acciones (App\Support\Permisos) da exactamente lo que daban las
 * reglas que estaban copiadas en cada sitio. Cada `antes` de abajo es la
 * expresión tal como estaba escrita el 2026-12-22, antes de pasarla a la tabla.
 */
class PermisosTest extends TestCase
{
    private const FLAGS = [
        'gestiona_produccion', 'acceso_produccion', 'acceso_despacho', 'acceso_reserva', 'edita_catalogo', 'edita_prefabricados',
        'crea_productos', 'edita_reserva',
        'recarga_telas', 'acceso_telas', 'facturacion', 'acceso_reportes', 'es_super_admin', 'activo',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol'); $t->unsignedBigInteger('rol_id')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable();
            foreach (array_keys(ModulosDeVenta::TODOS) as $c) $t->boolean($c)->default(false);
            $t->boolean('es_super_admin')->default(false); $t->boolean('activo')->default(true);
            $t->boolean('independiente')->default(false); $t->boolean('no_usa_programa')->default(false);
            $t->timestamps();
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->nullable();
        });
        DB::table('tipos_proceso')->insert(['id' => 1, 'clave' => 'tapizado', 'nombre' => 'Tapizado']);
    }

    /** Las expresiones de antes, copiadas de su sitio. */
    private function antes(Usuario $u): array
    {
        $superAdmin = fn () => RangoDeUsuarios::esSuperAdmin($u)
            || ($u->rol === 'supervisor' && RangoDeUsuarios::superAdmins()->isEmpty());

        return [
            // ProduccionController: if ($usuario->rol !== 'supervisor' && ! $usuario->gestionaProduccion()) → 403
            'produccion.manejar'          => ! ($u->rol !== 'supervisor' && ! $u->gestionaProduccion()),
            // CargaTrabajoController
            'carga_trabajo.ver'           => ! ($u->rol !== 'supervisor' && ! $u->veProduccion()),
            'taller.configurar'           => ! ($u->rol !== 'supervisor'),
            'taller.prefabricados'        => $superAdmin(),
            'auditoria.ver'               => $superAdmin(),
            'devoluciones.recoger'        => $u->rol === 'supervisor' || (bool) $u->acceso_despacho || (bool) $u->gestiona_produccion,
            'garantias.decidir'           => $u->rol === 'supervisor' || (bool) $u->gestiona_produccion,
            'garantias.decidir_con_plata' => $u->rol === 'supervisor',
            'inventario.ver_valor'        => $u->rol === 'supervisor',
            // PrefabricadoController: $u->rol !== 'supervisor' && ! $u->tienePermiso('edita_catalogo')
            'catalogo.editar'             => ! ($u->rol !== 'supervisor' && ! $u->tienePermiso('edita_catalogo')),
            'reserva.manejar'             => ! ($u->rol !== 'supervisor' && ! $u->acceso_reserva),
            'prefabricados.ver'           => $u->vePrefabricados(),
            // Permiso nuevo (2026-12-24): editar los productos, aparte de verlos y moverlos.
            'prefabricados.editar'        => $u->vePrefabricados() && (bool) $u->edita_prefabricados,
            // Permisos dentro de cada módulo (2026-12-24).
            'catalogo.crear'              => (bool) $u->crea_productos,
            'reserva.editar'              => $u->rol === 'supervisor' || ($u->acceso_reserva && $u->edita_reserva),
            'telas.recargar'              => $u->recarga_telas || $u->rol === 'supervisor',
            'telas.descontar'             => $u->rol === 'supervisor' || (bool) $u->acceso_telas,
            'facturacion.usar'            => $u->activo !== false && ($u->rol === 'supervisor' || (bool) $u->facturacion),
            'roles.gestionar'             => ! ($u->rol !== 'supervisor'),
            'saldo_a_favor.devolver'      => ! ($u->rol !== 'supervisor'),
            'saldo_a_favor.aplicar'       => $u->rol === 'supervisor',
            'conciliacion.usar'           => $u->activo !== false && ($u->rol === 'supervisor' || $u->tienePermiso('acceso_finanzas') || (bool) $u->facturacion),
            'ordenes.reasignar_vendedor'  => ! ($u->rol !== 'supervisor'),
            // CambiosDePlata::requiereAprobacion: $usuario->rol !== 'supervisor' && …
            'cambios_plata.aprobar'       => ! ($u->rol !== 'supervisor'),
            'ordenes.tocar_todas'         => $u->tocaCualquierOrden(),
            'ordenes.abrir_todas'         => $u->abreCualquierOrden(),
            'produccion.ver'              => $u->veProduccion(),
            'reportes.ver'                => $u->veReportes(),
            // Ciclo de compras (2026-12-22): aprobar es de supervisor; el precio en recetas, como en Compras.
            'compras.aprobar'             => $u->rol === 'supervisor',
            // Costos (2026-12-26): permisos nuevos; antes el cotizador solo pedía sesión.
            'costos.ver'                  => $u->rol === 'supervisor' || $u->acceso_costos || $u->rol === 'ebanista',
            'cotizador.usar'              => $u->rol === 'supervisor' || $u->acceso_costos || $u->rol === 'ebanista'
                                              || $u->tienePermiso('acceso_nueva_orden') || $u->tienePermiso('acceso_cotizaciones') || $u->tienePermiso('acceso_ordenes'),
            'compras.precio_en_recetas'   => $u->tienePermiso('acceso_costos') || $u->rol === 'ebanista',
            // Orden de producción (2026-12-22): lo gastado lo dice quien ve el taller; el costo, Costos.
            'produccion.consumo'          => $u->rol === 'supervisor' || $u->veProduccion() || $u->gestionaProduccion(),
            'produccion.ver_costo'        => $u->rol === 'supervisor' || $u->tienePermiso('acceso_costos'),
        ];
    }

    /** Todas las combinaciones de rol y de un par de marcas, con y sin oficio en el taller. */
    private function personas(): \Generator
    {
        $i = 0;
        foreach (['supervisor', 'vendedor', 'ebanista', 'conductor', 'operario'] as $rol) {
            foreach (self::FLAGS as $a) {
                foreach ([null, ...self::FLAGS] as $b) {
                    foreach ([false, true] as $conOficio) {
                        $i++;
                        $marcas = array_fill_keys(self::FLAGS, false) + ['activo' => true];
                        $marcas['activo'] = true;
                        $marcas[$a] = $a === 'activo' ? false : true;
                        if ($b) $marcas[$b] = $b === 'activo' ? false : true;
                        $u = Usuario::forceCreate(['nombre' => "P{$i}", 'email' => "p{$i}@d.com", 'password' => 'x', 'rol' => $rol] + $marcas);
                        if ($conOficio) {
                            DB::table('proceso_trabajadores')->insert(['usuario_id' => $u->id, 'tipo_proceso_id' => 1]);
                        }
                        RangoDeUsuarios::olvidar();
                        yield "{$rol} +{$a}" . ($b ? "+{$b}" : '') . ($conOficio ? ' (taller)' : '') => $u;
                        DB::table('proceso_trabajadores')->delete();
                        DB::table('usuarios')->delete();
                    }
                }
            }
        }
    }

    public function test_cada_accion_da_lo_mismo_que_la_regla_de_antes(): void
    {
        $vistas = 0;
        foreach ($this->personas() as $quien => $u) {
            foreach ($this->antes($u) as $accion => $esperado) {
                $this->assertSame($esperado, $u->puede($accion), "{$accion} para {$quien}");
                $this->assertSame($esperado, Gate::forUser($u)->allows($accion), "Gate {$accion} para {$quien}");
            }
            $vistas++;
        }
        $this->assertGreaterThan(500, $vistas);
    }

    /** Todas las acciones sin registro están cubiertas por la prueba de arriba. */
    public function test_la_prueba_cubre_todas_las_acciones_sin_registro(): void
    {
        $u = Usuario::forceCreate(['nombre' => 'X', 'email' => 'x@d.com', 'password' => 'x', 'rol' => 'vendedor']);
        $sinRegistro = array_keys(array_filter(Permisos::ACCIONES, fn ($a) => $a[2] === null));

        $this->assertEqualsCanonicalizing($sinRegistro, array_keys($this->antes($u)));
    }

    public function test_cada_modulo_es_una_accion_que_lee_su_columna(): void
    {
        $u = Usuario::forceCreate(['nombre' => 'X', 'email' => 'x@d.com', 'password' => 'x', 'rol' => 'operario',
                                   'acceso_costos' => true]);

        $this->assertTrue($u->puede('modulo.acceso_costos'));
        $this->assertFalse($u->puede('modulo.acceso_nomina'));
        $this->assertContains('modulo.acceso_costos', Permisos::deLaSesion($u));
    }

    public function test_una_accion_que_no_existe_revienta(): void
    {
        $u = Usuario::forceCreate(['nombre' => 'X', 'email' => 'x@d.com', 'password' => 'x', 'rol' => 'supervisor']);

        $this->expectException(\InvalidArgumentException::class);
        $u->puede('ordenes.borrar_todo');
    }

    /** Toda acción que pregunta el código existe en la tabla (un error de dedo revienta en producción). */
    public function test_el_codigo_solo_pregunta_acciones_que_existen(): void
    {
        $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        $vistas = [];
        foreach ($archivos as $f) {
            if ($f->getExtension() !== 'php') continue;
            preg_match_all("/(?:->puede|->can|Gate::(?:allows|denies|authorize))\\('([a-z_]+\\.[a-z_.]+)'/", file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $clave) $vistas[$clave] = $f->getFilename();
        }

        $this->assertNotEmpty($vistas);
        foreach ($vistas as $clave => $archivo) {
            $this->assertTrue(Permisos::existe($clave), "{$archivo} pregunta \"{$clave}\", que no está en Permisos");
        }
    }
}
