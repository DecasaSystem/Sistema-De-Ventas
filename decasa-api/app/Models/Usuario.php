<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\ModulosDeVenta;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Usuario extends Authenticatable
{
    use Auditable;
    use Concerns\DeLaEmpresa;

    use HasApiTokens, Notifiable;

    protected $table = 'usuarios';

    const UPDATED_AT = null;

    /**
     * `rol` (el string) sigue siendo una columna real, sincronizada sola con
     * el rol asignado: su clave en los de fábrica, la palabra de su arquetipo
     * en los que crea la empresa (Rol::rolEnElCodigo). Así, los sitios que ya
     * comparan `$usuario->rol === 'ebanista'` —o lo hacen en una consulta
     * SQL, como `Usuario::where('rol', 'ebanista')`— siguen funcionando
     * exactamente igual, sin enterarse de que el rol ahora es configurable.
     */
    protected static function booted(): void
    {
        static::saving(function (Usuario $usuario) {
            if ($usuario->isDirty('rol_id') && $usuario->rol_id) {
                // La palabra con la que se comporta, no la clave: un rol nuevo
                // de tipo supervisor tiene que ser `supervisor` (Rol::rolEnElCodigo).
                $usuario->rol = Rol::find($usuario->rol_id)?->rolEnElCodigo() ?? $usuario->rol;
            }
            // Desde cuándo vende por su cuenta (usuario, 2026-12-22): lo que
            // cobró antes se queda en la caja de la tienda donde entró, solo lo
            // de después va a su caja propia (CajaController::esDeCajaPropia).
            if ($usuario->isDirty('independiente')
                && \App\Support\Esquema::columna('usuarios', 'independiente_desde')) {
                $usuario->independiente_desde = $usuario->independiente ? now() : null;
            }
        });
    }

    protected $fillable = [
        'nombre',
        'email',
        'password',
        // Con qué cuenta de Google entra, si es que usa ese botón.
        'google_id',
        'rol',
        'rol_id',
        'facturacion',

        'independiente',
        'notif_asignar_fecha',
        'notif_stock',
        'acceso_redes',
        'acceso_comisiones',
        // Cambiar las reglas de comisión (ReglaComisionController).
        'acceso_reglas_comision',
        'recarga_telas',
        'acceso_telas',
        'acceso_surtir',
        'acceso_costos',
        'acceso_proveedores',
        'acceso_despacho',
        'acceso_entregas',
        'acceso_produccion',
        'gestiona_produccion',
        'acceso_reserva',
        'acceso_nomina',
        // Ve Finanzas (además de ser supervisor): la utilidad de la empresa.
        'acceso_finanzas',
        'acceso_reportes',
        'paga_comisiones',
        'acceso_compras',
        // Vender como módulos (App\Support\ModulosDeVenta).
        'acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
        'acceso_caja', 'acceso_consultas_costo', 'acceso_estadisticas',
        // Lo que se le agregó o quitó encima de su rol, y la marca de super
        // admin (la cuida RangoDeUsuarios).
        'modulos_ajustados', 'es_super_admin',
        // Permisos especiales (fase 6).
        'asigna_fechas', 'edita_catalogo', 'edita_prefabricados',
        'acceso_inventario', 'crea_productos', 'edita_reserva',
        // Traslados entre tiendas, aparte de Surtir (fase 7).
        'acceso_traslado',
        // Encargos: responder por herramientas es una cosa (`lleva_encargos`,
        // que le sirve hasta a quien no entra al programa) y administrar el
        // módulo es otra (`acceso_encargos`).
        'lleva_encargos',
        // Ver quién tiene qué es una cosa; pasar revista y decidir qué se
        // descuenta es otra, y esa es de una persona en concreto.
        'acceso_encargos',
        'revisa_encargos',
        'encargo_revision_dias',
        've_todas_ordenes',
        'ordenes_solo_suyas',
        // Le aparece el switch de "no se le resta el IVA" al crear una FV2.
        'puede_fv2_sin_iva',
        // Trabajador de fábrica: sin login, sin tienda, sin permisos.
        'cedula',
        // Los pone cada uno en Configuración (MisDatosController) o en su ficha.
        'telefono', 'emergencia_nombre', 'emergencia_telefono',
        'no_usa_programa',
        'apto_comisiones',
        // Se puede compartir una venta con él aunque no sea vendedor (un
        // conductor que ayudó a cerrarla). Ver puedeCompartirVentas().
        'apto_compartir_ventas',
        'apto_produccion',
        'nomina_sueldo_id',
        'nomina_desde',
        'nomina_bonificacion_id',
        // Si recibe auxilio de transporte y si se le descuenta seguridad
        // social. Los valores viven en el sueldo; aquí solo si le aplican.
        'nomina_auxilio',
        'nomina_seguridad_social',
        // Prestaciones y liquidación: cuándo se retiró, qué contrato tenía y a
        // qué fondo se le consignan las cesantías.
        'nomina_retiro',
        'nomina_tipo_contrato',
        'nomina_fondo_cesantias',
        // Ficha completa (2026-12-22): fin del contrato, afiliaciones y cuenta de pago.
        'nomina_fin_contrato', 'nomina_eps', 'nomina_fondo_pension', 'nomina_caja_compensacion', 'nomina_arl',
        'nomina_banco', 'nomina_tipo_cuenta', 'nomina_cuenta',
        'periodicidad',
        'tienda_default_id',
        'activo',
        'firma_url',
        // Qué módulos puso cada quien en la barra de abajo (nombres de ruta).
        'nav_favoritos',
        'nav_mas',
        // El supervisor ve (o esconde) la plata del inventario. Ver AuthController::guardarInventario.
        'ver_valor_inventario',
        'ver_valor_reserva',
        'created_at',
    ];

    protected $hidden = ['password', 'dos_pasos_secreto', 'dos_pasos_codigos', 'dos_pasos_ultimo', 'dos_pasos_plazo',
        // Son de la persona: solo los da quien los pide a propósito, no cada orden que trae a su vendedor.
        'telefono', 'emergencia_nombre', 'emergencia_telefono'];

    protected function casts(): array
    {
        return [
            'password'            => 'hashed',
            'activo'              => 'boolean',
            'facturacion'         => 'boolean',
            'independiente'       => 'boolean',
            'independiente_desde' => 'datetime',
            'notif_asignar_fecha' => 'boolean',
            'notif_stock'         => 'boolean',
            // Grupos de avisos apagados (App\Support\TiposNotificacion).
            'notificaciones_apagadas' => 'array',
            // Grupos que le llegan como urgentes (null = de fábrica: menciones).
            'notificaciones_urgentes' => 'array',
            // Avisos repetitivos que le llegan en un resumen al día (TiposNotificacion::RESUMIBLES).
            'notificaciones_resumen'  => 'array',
            'acceso_redes'        => 'boolean',
            'acceso_comisiones'   => 'boolean',
            'acceso_reglas_comision' => 'boolean',
            'recarga_telas'       => 'boolean',
            'acceso_telas'        => 'boolean',
            'acceso_surtir'       => 'boolean',
            'acceso_costos'       => 'boolean',
            'acceso_proveedores'  => 'boolean',
            'acceso_despacho'     => 'boolean',
            'acceso_entregas'     => 'boolean',
            'acceso_produccion'   => 'boolean',
            'gestiona_produccion' => 'boolean',
            'acceso_reserva'      => 'boolean',
            'acceso_nomina'       => 'boolean',
            'acceso_finanzas'     => 'boolean',
            'acceso_reportes'     => 'boolean',
            'paga_comisiones'     => 'boolean',
            'acceso_compras'      => 'boolean',
            'acceso_nueva_orden'     => 'boolean',
            'acceso_ordenes'         => 'boolean',
            'acceso_clientes'        => 'boolean',
            'acceso_cotizaciones'    => 'boolean',
            'acceso_caja'            => 'boolean',
            'acceso_consultas_costo' => 'boolean',
            'acceso_estadisticas'    => 'boolean',
            'es_super_admin'         => 'boolean',
            'asigna_fechas'          => 'boolean',
            'edita_catalogo'         => 'boolean',
            'edita_prefabricados'    => 'boolean',
            'acceso_inventario'      => 'boolean',
            'crea_productos'         => 'boolean',
            'edita_reserva'          => 'boolean',
            'acceso_traslado'        => 'boolean',
            'modulos_ajustados'      => 'array',
            'lleva_encargos'      => 'boolean',
            'acceso_encargos'     => 'boolean',
            'revisa_encargos'     => 'boolean',
            've_todas_ordenes'    => 'boolean',
            'ordenes_solo_suyas'  => 'boolean',
            'puede_fv2_sin_iva'   => 'boolean',
            'no_usa_programa'     => 'boolean',
            'apto_comisiones'     => 'boolean',
            'apto_compartir_ventas' => 'boolean',
            'apto_produccion'     => 'boolean',
            'nomina_auxilio'      => 'boolean',
            'nomina_seguridad_social' => 'boolean',
            'nomina_desde'        => 'date',
            'nomina_retiro'       => 'date',
            'nav_favoritos'       => 'array',
            'nav_mas'             => 'array',
            'ver_valor_inventario' => 'boolean',
            'ver_valor_reserva'    => 'boolean',
        ];
    }

    /** Hasta cuántas personas pueden turnarse una misma sesión (contando a esta). */
    public const MAX_PERFILES = 4;

    /**
     * Con quiénes alterna, en el orden en que los agregó. Antes era una sola
     * cuenta (`perfil_alterno_id`); ahora hasta MAX_PERFILES - 1.
     *
     * `autorizado_at`: cuándo la otra persona escribió su contraseña (o la
     * confirmó desde un aparato con su sesión) para turnarse con esta cuenta.
     * Solo los autorizados se abren solos en otro aparato.
     */
    public function perfilesAlternos()
    {
        return $this->belongsToMany(Usuario::class, 'perfiles_alternos', 'usuario_id', 'alterno_id')
            ->withPivot('posicion', 'autorizado_at')->orderBy('perfiles_alternos.posicion');
    }

    /**
     * Cierra lo que tenga abierto con sus credenciales de antes (auditoría de
     * seguridad, 2026-12-24): las sesiones de todos sus aparatos (con sus avisos) y el permiso
     * que dio para que otra cuenta le abriera la sesión sola. Con correo nuevo
     * se suelta además la cuenta de Google enlazada, que era la del correo
     * viejo: si no, la persona no podría entrar con el nuevo.
     *
     * `$menosEsta`: la sesión desde la que lo está cambiando ella misma.
     */
    public function cortarAccesos(mixed $menosEsta = null, bool $correoNuevo = false): void
    {
        // Una invitación pendiente también es una forma de entrar.
        \App\Services\InvitarCuenta::anular($this);
        if ($correoNuevo && $this->correo_confirmado_at && ! $this->wasChanged('correo_confirmado_at')) {
            $this->forceFill(['correo_confirmado_at' => null])->save();
        }
        $sesion = $menosEsta instanceof \Laravel\Sanctum\PersonalAccessToken ? $menosEsta->getKey() : null;
        \App\Support\SesionesAbiertas::cerrarTodas($this, $sesion);
        // Y los aparatos en los que confiaba: que vuelvan a pedir el código.
        \App\Services\SegundoPaso::olvidarAparatos($this);

        if (\App\Support\Esquema::tabla('perfiles_alternos')
            && \App\Support\Esquema::columna('perfiles_alternos', 'autorizado_at')) {
            \DB::table('perfiles_alternos')->where('alterno_id', $this->id)->update(['autorizado_at' => null]);
        }
        if ($correoNuevo && \App\Support\Esquema::columna('usuarios', 'google_id')) {
            $this->forceFill(['google_id' => null])->save();
        }
    }

    /** La invitación que se le mandó y no ha aceptado (App\Services\InvitarCuenta). */
    public function invitacionViva()
    {
        return $this->hasOne(InvitacionCuenta::class)->whereNull('aceptada_at')->latestOfMany();
    }

    public function tiendaDefault()
    {
        return $this->belongsTo(Tienda::class, 'tienda_default_id');
    }

    /**
     * La tienda donde trabaja hoy: la de un reemplazo, apoyo o traslado vigente
     * (Trabajadores o Bonificaciones → Reemplazos) y, si no tiene ninguno, la
     * de su ficha.
     *
     * Es la que manda en lo del día a día —qué órdenes de tienda ve y cobra,
     * qué inventario mueve, desde dónde traslada, qué caja ve— (usuario,
     * 2026-12-22: quien va a cubrir a otra tienda trabaja con esa tienda, y
     * sus propias ventas las sigue viendo porque son suyas). La ficha
     * (`tienda_default_id`) sigue siendo a qué tienda pertenece: Reportes,
     * Estadísticas y Finanzas la usan y no se mueven con un reemplazo.
     */
    public function tiendaDeTrabajo(): ?int
    {
        return self::tiendaDeTrabajoDe((int) $this->id, $this->tienda_default_id ? (int) $this->tienda_default_id : null);
    }

    /**
     * Lo mismo para alguien de quien solo se tiene el id (y, si ya se sabe, su
     * ficha), un día cualquiera. Sin fecha, hoy en Bogotá.
     */
    public static function tiendaDeTrabajoDe(int $usuarioId, ?int $ficha = null, ?string $fecha = null): ?int
    {
        $movimiento = TiendaReemplazo::deLaPersonaEl($usuarioId, $fecha);
        if ($movimiento) return (int) $movimiento->tienda_id;

        if (func_num_args() < 2) {
            $ficha = ($v = self::where('id', $usuarioId)->value('tienda_default_id')) ? (int) $v : null;
        }

        return $ficha;
    }

    /** El movimiento que hoy lo tiene en otra tienda, si tiene uno. */
    public function movimientoDeHoy(): ?TiendaReemplazo
    {
        return TiendaReemplazo::deLaPersonaEl((int) $this->id);
    }

    /**
     * Quienes trabajan hoy en esa tienda: los de la ficha que no andan en otra
     * parte, y los que vinieron de reemplazo, apoyo o trasladados. Es la
     * versión para consultas de `tiendaDeTrabajo()`: a quién avisar que llegó
     * mercancía, a quién se puede arrobar, quién recibe un surtido…
     */
    public function scopeTrabajanHoyEn($query, ?int $tiendaId)
    {
        $vigentes = TiendaReemplazo::vigentesEl();
        $llegaron = $vigentes->filter(fn ($r) => (int) $r->tienda_id === (int) $tiendaId)
            ->pluck('usuario_id')->map(fn ($v) => (int) $v)->all();
        $afuera = $vigentes->filter(fn ($r) => (int) $r->tienda_id !== (int) $tiendaId)
            ->pluck('usuario_id')->map(fn ($v) => (int) $v)->all();

        return $query->where(fn ($q) => $q
            ->where(fn ($q2) => $q2->where('tienda_default_id', $tiendaId)
                ->when($afuera, fn ($q3) => $q3->whereNotIn('id', $afuera)))
            ->when($llegaron, fn ($q2) => $q2->orWhereIn('id', $llegaron)));
    }


    // ── Nómina ───────────────────────────────────────────────────────────────
    // Lo que antes vivía en el modelo Empleado, que era una segunda tabla de
    // personas paralela a esta. Un trabajador se crea una sola vez acá y
    // aparece solo en Nómina.

    public function sueldo()
    {
        return $this->belongsTo(NominaSueldo::class, 'nomina_sueldo_id');
    }

    /** El esquema de bonificación asignado. Null = no aplica para bono. */
    public function bonificacion()
    {
        return $this->belongsTo(NominaBonificacion::class, 'nomina_bonificacion_id');
    }

    public function pagosNomina()
    {
        return $this->hasMany(NominaPago::class, 'usuario_id');
    }

    public function ausencias()
    {
        return $this->hasMany(NominaAusencia::class, 'usuario_id');
    }

    /** Los préstamos que se le están descontando por cuotas. */
    public function prestamos()
    {
        return $this->hasMany(NominaPrestamo::class, 'usuario_id');
    }

    /**
     * El pago de nómina que llega más lejos. La liquidación lo usa para no
     * volver a pagar días que ya cubrió cuando cambió la frecuencia de pago
     * (NominaLiquidador::rangoSinLoPagado).
     */
    public function ultimoPagoNomina()
    {
        return $this->hasOne(NominaPago::class, 'usuario_id')->ofMany('fecha_fin', 'max');
    }

    /** Horas extra y recargos anotados (Nómina → Novedades → Horas extra). */
    public function horasExtra()
    {
        return $this->hasMany(NominaHoraExtra::class, 'usuario_id');
    }

    public function ajustes()
    {
        return $this->hasMany(NominaAjuste::class, 'usuario_id');
    }

    /** Vacaciones registradas en Prestaciones (la quincena las lee para saber qué días descansó). */
    public function vacaciones()
    {
        return $this->hasMany(NominaPrestacionPago::class, 'usuario_id')->where('tipo', 'vacaciones');
    }

    /** Sueldo entregado antes del día de pago (ver NominaAdelanto). */
    public function adelantos()
    {
        return $this->hasMany(NominaAdelanto::class, 'usuario_id');
    }

    public function producciones()
    {
        return $this->hasMany(NominaProduccion::class, 'usuario_id');
    }

    /** Lo que gana en un día completo. Sin sueldo asignado todavía, 0. */
    public function valorDiaEfectivo(): float
    {
        return $this->sueldo?->valorDiaEquivalente() ?? 0.0;
    }

    /** Lo que gana por hora — con esto se descuentan las faltas parciales. */
    public function valorHoraEfectivo(): float
    {
        return $this->sueldo?->valorHoraEquivalente() ?? 0.0;
    }

    /** Cuántas horas dura un día completo para este trabajador. */
    public function horasDiaEfectivo(): float
    {
        return (float) ($this->sueldo?->horas_dia ?? 8);
    }

    /** ¿Le toca auxilio de transporte? Nace activado; se apaga en su ficha. */
    public function recibeAuxilio(): bool
    {
        return (bool) ($this->nomina_auxilio ?? true);
    }

    /** ¿Se le descuenta seguridad social? Nace activado; se apaga en su ficha. */
    public function aportaSeguridadSocial(): bool
    {
        return (bool) ($this->nomina_seguridad_social ?? true);
    }

    /**
     * Sus excepciones a lo que paga la empresa por detrás: a quién no se le
     * paga pensión, quién tiene otra ARL (ver App\Services\CostoEmpleador).
     */
    public function conceptosEmpleador()
    {
        return $this->hasMany(\App\Models\NominaConceptoTrabajador::class, 'usuario_id');
    }

    /**
     * Auxilio de transporte por día — lo que se le suma por día trabajado y
     * lo que se resta por día de incapacidad. 0 si no le aplica.
     */
    public function valorAuxilioDiaEfectivo(): float
    {
        if (! $this->recibeAuxilio()) return 0.0;

        return $this->sueldo?->valorAuxilioDia() ?? 0.0;
    }

    /** Seguridad social por día — lo que se le descuenta. 0 si no le aplica. */
    public function valorSeguridadSocialDiaEfectivo(): float
    {
        if (! $this->aportaSeguridadSocial()) return 0.0;

        return $this->sueldo?->valorSeguridadSocialDia() ?? 0.0;
    }

    /** El auxilio mensual del que se prorratea el ciclo. 0 si no le aplica. */
    public function valorAuxilioMesEfectivo(): float
    {
        if (! $this->recibeAuxilio()) return 0.0;

        return (float) ($this->sueldo?->valor_auxilio_mes ?? 0);
    }

    /** La seguridad social mensual de la que se prorratea el ciclo. 0 si no le aplica. */
    public function valorSeguridadSocialMesEfectivo(): float
    {
        if (! $this->aportaSeguridadSocial()) return 0.0;

        return (float) ($this->sueldo?->valor_seguridad_social_mes ?? 0);
    }

    /** El nombre del sueldo que tiene asignado. */
    public function labelEfectivo(): string
    {
        return $this->sueldo?->nombre ?? 'Sin sueldo asignado';
    }

    public function labelPeriodicidad(): string
    {
        return \App\Services\CicloNomina::label($this->periodicidad);
    }

    /**
     * ¿Se le puede liquidar nómina? Hace falta tener un sueldo asignado; sin
     * eso la liquidación daría $0 y ese cero se vería igual que un pago real.
     */
    public function liquidable(): bool
    {
        return $this->activo && $this->nomina_sueldo_id !== null;
    }

    /**
     * ¿Solo ve las órdenes que él mismo vendió?
     *
     * Un vendedor ve lo suyo, salvo que se le active "puede ver todas las
     * órdenes". La regla vive acá porque se pregunta en una docena de sitios
     * —la lista, el detalle, los pagos, producción, restauraciones— y con la
     * condición repetida a mano bastaba con olvidarla en uno para que alguien
     * viera la orden pero no pudiera abrir sus pagos.
     */
    public function soloVeSusOrdenes(): bool
    {
        return $this->rol === 'vendedor' && ! $this->ve_todas_ordenes;
    }

    /**
     * ¿En el módulo Órdenes le salen solo las suyas, sin ser vendedor?
     *
     * Se escoge al darle el módulo (usuario, 2026-12-18); sin escoger, todas
     * para mirar. Al vendedor no le aplica: lo suyo y lo de su tienda es su
     * mínimo, y lo amplía "ve todas". Qué son "las suyas": Orden::scopeSuyas.
     */
    public function enOrdenesSoloLasSuyas(): bool
    {
        return ! in_array($this->rol, ['vendedor', 'supervisor'], true) && (bool) $this->ordenes_solo_suyas;
    }

    /**
     * ¿Puede cobrar y editar cualquier orden, aunque no sea suya ni de su tienda?
     *
     * Solo el supervisor. El vendedor con "puede ver todas las órdenes" las VE
     * todas, pero solo hace cosas en las suyas y las de su tienda (usuario,
     * 2026-12-18; antes también cobraba y editaba las ajenas). Y los demás: las reglas decían "si no es vendedor, puede todo", y
     * alguien del taller con el módulo Órdenes cobraba y cancelaba ventas de
     * cualquier tienda (revisión del 2026-12-18). Los demás, solo lo que
     * vendieron ellos. Ver no es tocar: para ver está abreCualquierOrden().
     */
    public function tocaCualquierOrden(): bool
    {
        return $this->rol === 'supervisor';
    }

    /**
     * ¿Puede abrir cualquier orden (solo mirarla)?
     *
     * Al vendedor lo rige lo de siempre (lo suyo y lo de su tienda, salvo "ve
     * todas" o facturación). A los demás, tener un módulo que trabaja sobre las
     * órdenes: antes bastaba con no ser vendedor, así que un conductor o alguien
     * del taller sin ningún módulo abría cualquiera por su número.
     */
    public function abreCualquierOrden(): bool
    {
        if ($this->tocaCualquierOrden() || (bool) $this->facturacion) return true;
        if ($this->rol === 'vendedor') return (bool) $this->ve_todas_ordenes;

        return ($this->tienePermiso('acceso_ordenes') && ! $this->enOrdenesSoloLasSuyas())
            || (bool) $this->acceso_despacho
            || (bool) $this->acceso_costos
            || (bool) $this->acceso_comisiones
            || (bool) $this->acceso_finanzas
            || (bool) $this->acceso_reportes
            || $this->gestionaProduccion()
            // Última: puede ir a la base a buscar qué pasos lleva.
            || $this->veProduccion();
    }

    /**
     * ¿Tiene prendido este permiso? Lo usa el middleware `permiso:`.
     *
     * Los módulos de venta (ModulosDeVenta) son columnas nuevas: si la fila
     * no las trae (esquema de pruebas montado a mano, o antes de migrar), vale
     * lo de antes —los tenía todo el que no fuera conductor ni despachador—,
     * para que el cambio no le cierre la venta a nadie por un descuido.
     */
    /**
     * Permisos especiales que antes eran solo del supervisor (fase 6). Sin la
     * columna (pruebas con esquema a mano, o antes de migrar), vale lo de
     * antes: los tiene el supervisor.
     */
    public const PERMISOS_ESPECIALES = ['asigna_fechas', 'edita_catalogo'];

    /**
     * ¿Puede hacer esta acción? La tabla de acciones y sus reglas vive en
     * App\Support\Permisos (ej. `puede('produccion.manejar')`,
     * `puede('orden.cobrar', $orden)`). Una regla de "quién puede" nueva va
     * allá, no como otra comparación de rol suelta.
     */
    public function puede(string $accion, mixed $registro = null): bool
    {
        return \App\Support\Permisos::tiene($this, $accion, $registro);
    }

    public function tienePermiso(string $columna): bool
    {
        // Reportes y pagar bonificaciones: el supervisor siempre, como antes;
        // a los demás se les da (usuario, 2026-12-18).
        if (in_array($columna, ['acceso_reportes', 'paga_comisiones'], true) && $this->rol === 'supervisor') {
            return true;
        }
        if (ModulosDeVenta::es($columna) && ! array_key_exists($columna, $this->getAttributes())) {
            return ModulosDeVenta::comoAntes($this->rol);
        }
        if (in_array($columna, self::PERMISOS_ESPECIALES, true) && ! array_key_exists($columna, $this->getAttributes())) {
            return $this->rol === 'supervisor';
        }
        // Sin la columna vale lo de antes: editaba quien veía Prefabricados
        // (eso lo mira aparte la acción prefabricados.editar), y ver
        // Inventario o crear un producto no pedía permiso.
        if (in_array($columna, ['edita_prefabricados', 'acceso_inventario', 'crea_productos'], true) && ! array_key_exists($columna, $this->getAttributes())) {
            return true;
        }
        // Traslado (fase 7): antes de la columna, crear un traslado no pedía
        // ningún permiso. Sin ella vale lo de antes.
        if ($columna === 'acceso_traslado' && ! array_key_exists($columna, $this->getAttributes())) {
            return true;
        }

        return (bool) $this->getAttribute($columna);
    }

    /** ¿Ve las cifras de toda la empresa (Reportes)? Sin esto, solo lo suyo. */
    public function veReportes(): bool
    {
        return $this->tienePermiso('acceso_reportes');
    }

    /**
     * Qué arquetipos pueden vender por su cuenta.
     *
     * Vendedor, obvio. Y supervisor: Henry lleva el taller —y para eso
     * necesita el rol— pero sigue vendiendo como independiente, con su
     * propia caja, su 5% y la mitad que le abona a un almacén. Antes pasarlo
     * a supervisor le quitaba la marca y lo metía a una tienda, y perdía
     * todo eso. Un conductor o alguien de fábrica independiente no
     * significa nada.
     */
    public static function puedeSerIndependiente(?string $arquetipo): bool
    {
        return in_array($arquetipo, ['vendedor', 'supervisor'], true);
    }

    /** Los roles que venden por oficio: con ellos siempre se puede vender y compartir. */
    public const ROLES_DE_VENTA = ['vendedor', 'supervisor'];

    /**
     * ¿Puede quedar como el vendedor de una orden?
     *
     * Vendedores y supervisores siempre; cualquier otro (un conductor, alguien
     * del taller) solo si en su ficha está "Apto para ventas"
     * (`apto_comisiones`, usuario 2026-11-25: "los mismos trabajadores que no
     * son vendedores ayudan a cerrar ventas o incluso las hacen"). Los
     * independientes también, sean del rol que sean (Henry es ebanista).
     */
    public function puedeVender(): bool
    {
        return in_array($this->rol, self::ROLES_DE_VENTA, true)
            || (bool) $this->independiente
            || (bool) $this->apto_comisiones;
    }

    /** ¿Se puede compartir una venta con él? Quien puede vender, y quien tiene "Apto para compartir ventas". */
    public function puedeCompartirVentas(): bool
    {
        return $this->puedeVender() || (bool) ($this->apto_compartir_ventas ?? false);
    }

    /**
     * ¿Ayuda a vender sin ser de ventas? (no es vendedor, ni supervisor, ni
     * independiente). Para bonificaciones no tiene tienda: cobra su 5 % directo
     * y lo suyo no suma a la meta de nadie (ComisionController::esAyudanteDeVentas).
     */
    public function ayudaEnVentas(): bool
    {
        return ! in_array($this->rol, self::ROLES_DE_VENTA, true) && ! $this->independiente;
    }

    /**
     * Los que pueden ENTRAR al programa.
     *
     * La gente de fábrica está marcada como que no lo usa: no tiene correo ni
     * contraseña, así que nunca va a abrir "Mis pasos". Ponerlos como
     * encargados de un proceso deja el paso sin nadie que lo vea, y en el
     * taller eso se traduce en un mueble parado esperando a alguien que no va
     * a llegar.
     */
    /**
     * Los que tienen que ver con el taller.
     *
     * Sin esto las listas de producción traían a todo el mundo —conductores,
     * cajeros, vendedores— y había que buscar entre cincuenta nombres al que
     * de verdad estaba ahí.
     */
    /**
     * ¿Puede al menos MIRAR el tablero del taller?
     *
     * Con el permiso, o por llevar algún paso: a quien le asignan trabajo hay
     * que dejarlo ver en qué va la pieza que le toca, si no llega a su paso a
     * ciegas. Las dos pantallas van juntas por eso.
     */
    public function veProduccion(): bool
    {
        return (bool) $this->acceso_produccion
            || count($this->procesosQuePuedeTrabajar()) > 0;
    }

    /**
     * ¿Ve y mueve los Prefabricados (esqueletos, asientos sin tapizar…)?
     * Quien ve la Reserva o la Producción (usuario, 2026-12-11).
     */
    public function vePrefabricados(): bool
    {
        return $this->rol === 'supervisor'
            || (bool) $this->acceso_reserva
            || $this->veProduccion();
    }

    /** ¿Puede además arrancar procesos y mover producciones? */
    public function gestionaProduccion(): bool
    {
        return (bool) $this->gestiona_produccion;
    }

    /**
     * A quién le llegan los avisos de facturar una orden de esta tienda: los
     * facturadores que venden en esa tienda y los que facturan sin vender (el
     * contador, que no es de ninguna tienda). Antes se buscaba solo
     * `rol = vendedor`, y un contador con Facturación no se enteraba de nada
     * (docs/PROYECTO.md §7, fase 5).
     */
    public function scopeFacturadoresDe($query, ?int $tiendaId)
    {
        return $query->where('facturacion', true)->where('activo', true)
            ->where(fn ($q) => $q->where('rol', '!=', 'vendedor')->where('rol', '!=', 'supervisor')
                ->orWhere(fn ($q2) => $q2->where('rol', 'vendedor')->trabajanHoyEn($tiendaId)));
    }

    public function scopeAptoProduccion($query)
    {
        return $query->where('apto_produccion', true);
    }

    /** Con correo, contraseña, activa y con programa: el candado de todas las puertas (AuthController, RecuperarClave). */
    public function scopePuedeEntrar($query)
    {
        return $query->whereNotNull('email')->whereNotNull('password')->where('no_usa_programa', false)->where('activo', true);
    }

    public function scopeUsaElPrograma($query)
    {
        return $query->where('no_usa_programa', false);
    }

    /** Procesos que se le asignaron a esta persona en concreto. */
    public function procesosAsignados()
    {
        return $this->belongsToMany(TipoProceso::class, 'proceso_trabajadores', 'usuario_id', 'tipo_proceso_id');
    }

    /** Cada paso de producción en el que participó, con horas y calificación. */
    public function participacionesPaso()
    {
        return $this->hasMany(PasoTrabajador::class, 'usuario_id');
    }

    /**
     * La hoja de vida del trabajador en el taller.
     *
     * No se guarda en columnas: se calcula. Un promedio denormalizado se
     * desincroniza en cuanto alguien corrige una calificación o se borra un
     * paso, y un ranking equivocado manda trabajo a quien no debe.
     *
     * @return array{calificaciones:int, calidad_promedio:?float, pasos:int, horas_totales:float, horas_promedio:?float}
     */
    public function desempenoTaller(): array
    {
        $filas = $this->participacionesPaso()
            ->selectRaw('COUNT(*) AS pasos')
            ->selectRaw('COUNT(calidad) AS calificaciones')
            ->selectRaw('AVG(calidad) AS calidad_promedio')
            ->selectRaw('COALESCE(SUM(horas), 0) AS horas_totales')
            ->selectRaw('AVG(horas) AS horas_promedio')
            ->first();

        return [
            'pasos'            => (int) ($filas->pasos ?? 0),
            'calificaciones'   => (int) ($filas->calificaciones ?? 0),
            'calidad_promedio' => $filas?->calidad_promedio !== null
                ? round((float) $filas->calidad_promedio, 2) : null,
            'horas_totales'    => round((float) ($filas->horas_totales ?? 0), 2),
            'horas_promedio'   => $filas?->horas_promedio !== null
                ? round((float) $filas->horas_promedio, 2) : null,
        ];
    }

    /**
     * Qué pasos del taller lleva esta persona.
     *
     * Sale de lo que se le haya asignado, y de nada más. Antes también salía
     * de un "perfil de producción" que abría en bloque todos los pasos de una
     * especialidad, y eso era lo que obligaba a ponerle a Henry el rol de
     * Ebanista para que le llegaran sus pasos, cuando lo que él es de verdad
     * es un vendedor independiente encargado de esos pasos.
     *
     * Si se pide una línea (restauración o mueble nuevo) y el taller las lleva
     * aparte, salen solo los procesos que trabaja EN ESA línea. Quien quedó en
     * 'ambas' aparece en las dos: separar es para donde hay dos encargados
     * distintos, no para obligar a repartir todo el taller.
     *
     * Sin línea —o con el interruptor apagado— devuelve todo lo suyo, que es
     * lo que necesita "¿ve el tablero de producción?".
     */
    public function procesosQuePuedeTrabajar(?string $linea = null): array
    {
        // Sus procesos se piden UNA vez con la línea de cada uno, y el filtro
        // se hace en memoria. La misma pregunta se repite varias veces por
        // petición —al comprobar el acceso, al armar el filtro de cada línea,
        // al notificar— y cada una era un viaje a la base.
        $this->procesosCache ??= $this->procesosAsignados()
            ->where('activo', true)
            ->pluck('proceso_trabajadores.linea', 'clave')
            ->all();

        if ($linea === null || ! TipoProceso::separaRestauraciones()) {
            return array_keys($this->procesosCache);
        }

        return array_keys(array_filter(
            $this->procesosCache,
            fn ($suya) => in_array($suya ?? TipoProceso::LINEA_AMBAS, [TipoProceso::LINEA_AMBAS, $linea], true)
        ));
    }

    /** [clave del proceso => su línea]. Se resuelve una vez por petición. */
    private ?array $procesosCache = null;

    // ── Encargos ─────────────────────────────────────────────────────────────

    /** Las herramientas y equipos que se le entregaron, incluidos los cerrados. */
    public function encargos()
    {
        return $this->hasMany(Encargo::class, 'usuario_id');
    }

    /** Las veces que se le ha pasado revista a lo que tiene. */
    public function revisionesEncargo()
    {
        return $this->hasMany(EncargoRevision::class, 'usuario_id');
    }

    public function rolAsignado()
    {
        return $this->belongsTo(Rol::class, 'rol_id');
    }

    public function ordenes()
    {
        return $this->hasMany(Orden::class, 'vendedor_id');
    }

    public function pagos()
    {
        return $this->hasMany(Pago::class, 'vendedor_id');
    }

    public function movimientos()
    {
        return $this->hasMany(InventarioMovimiento::class, 'usuario_id');
    }

    public function comisiones()
    {
        return $this->hasMany(\App\Models\Comision::class, 'vendedor_id');
    }
}
