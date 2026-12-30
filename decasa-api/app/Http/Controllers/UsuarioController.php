<?php

namespace App\Http\Controllers;

use App\Models\Rol;
use App\Models\Tienda;
use App\Models\Usuario;
use App\Services\InvitarCuenta;
use App\Services\NotificacionService;
use App\Support\Esquema;
use App\Support\ModulosDeVenta;
use App\Support\QuienCambiaElSueldo;
use App\Support\ClaveReciente;
use App\Support\RangoDeUsuarios;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UsuarioController extends Controller
{
    /** Un solo sitio que define qué se devuelve de un usuario. */
    private function comoJson(Usuario $u): array
    {
        return [
            'id'                  => $u->id,
            'nombre'              => $u->nombre,
            'cedula'              => $u->cedula,
            'telefono'            => $u->telefono,
            'emergencia_nombre'   => $u->emergencia_nombre,
            'emergencia_telefono' => $u->emergencia_telefono,
            'email'               => $u->email,
            // Trabajador de fábrica: sin login, sin tienda, sin permisos. Su
            // rol hace de oficio (Lijador, Laquero...) y aparece en Nómina.
            'no_usa_programa'     => (bool) $u->no_usa_programa,
            // Entra con contraseña y código de una app (App\Services\SegundoPaso).
            'dos_pasos'           => \App\Services\SegundoPaso::activo($u),
            // Si el correo es suyo de verdad, y la invitación que tiene pendiente.
            ...InvitarCuenta::estado($u),
            'dos_pasos_obligatorio' => ! $u->no_usa_programa && \App\Services\SegundoPaso::obligatorio($u),
            'apto_comisiones'     => (bool) $u->apto_comisiones,
            'apto_compartir_ventas' => (bool) ($u->apto_compartir_ventas ?? false),
            'apto_produccion'     => (bool) $u->apto_produccion,
            'periodicidad'        => $u->periodicidad,
            'nomina_sueldo_id'    => $u->nomina_sueldo_id,
            'rol'                 => $u->rol,
            'rol_id'              => $u->rol_id,
            'rol_nombre'          => $u->relationLoaded('rolAsignado') ? $u->rolAsignado?->nombre : null,
            'arquetipo'           => $u->relationLoaded('rolAsignado') ? $u->rolAsignado?->arquetipo : null,
            'facturacion'         => (bool) $u->facturacion,
            'independiente'       => (bool) $u->independiente,
            'notif_asignar_fecha' => (bool) $u->notif_asignar_fecha,
            'notif_stock'         => (bool) $u->notif_stock,
            'acceso_redes'        => (bool) $u->acceso_redes,
            'acceso_comisiones'   => (bool) $u->acceso_comisiones,
            'acceso_reglas_comision' => (bool) ($u->acceso_reglas_comision ?? false),
            'recarga_telas'       => (bool) $u->recarga_telas,
            'acceso_telas'        => (bool) $u->acceso_telas,
            'acceso_surtir'       => (bool) $u->acceso_surtir,
            'acceso_traslado'     => $u->tienePermiso('acceso_traslado'),
            'acceso_costos'       => (bool) $u->acceso_costos,
            'acceso_proveedores'  => (bool) $u->acceso_proveedores,
            'acceso_despacho'     => (bool) $u->acceso_despacho,
            'acceso_entregas'     => (bool) $u->acceso_entregas,
            'acceso_produccion'   => (bool) $u->acceso_produccion,
            'gestiona_produccion' => (bool) $u->gestiona_produccion,
            'acceso_reserva'      => (bool) $u->acceso_reserva,
            'acceso_nomina'       => (bool) $u->acceso_nomina,
            'acceso_finanzas'     => (bool) $u->acceso_finanzas,
            'acceso_reportes'     => (bool) ($u->acceso_reportes ?? false),
            'paga_comisiones'     => (bool) ($u->paga_comisiones ?? false),
            'acceso_compras'      => (bool) $u->acceso_compras,
            // Vender como módulos (ModulosDeVenta).
            ...collect(array_keys(ModulosDeVenta::MODULOS))->mapWithKeys(fn ($c) => [$c => $u->tienePermiso($c)])->all(),
            // Permisos especiales (fase 6).
            'asigna_fechas'       => $u->tienePermiso('asigna_fechas'),
            'edita_catalogo'      => $u->tienePermiso('edita_catalogo'),
            'edita_prefabricados' => $u->tienePermiso('edita_prefabricados'),
            'acceso_inventario'   => $u->tienePermiso('acceso_inventario'),
            'crea_productos'      => $u->tienePermiso('crea_productos'),
            'edita_reserva'       => $u->tienePermiso('edita_reserva'),
            // Lo que trae su rol y lo que se le agregó o quitó encima, para que
            // la ficha diga "del rol / agregado / quitado".
            'modulos_del_rol'     => ModulosDeVenta::delRol($u->relationLoaded('rolAsignado') ? $u->rolAsignado : null, $u->rol),
            'modulos_ajustados'   => $u->modulos_ajustados ?? [],
            'es_super_admin'      => (bool) ($u->es_super_admin ?? false),
            // Rangos: si quien mira puede cambiarle permisos (y si no, por qué).
            'no_lo_puedes_cambiar' => auth()->user() ? $this->porQueNoLoCambia(auth()->user(), $u) : null,
            // Responde por herramientas (le sirve a cualquiera, use o no el
            // programa) / administra el módulo de Encargos (eso sí es del
            // programa).
            'lleva_encargos'      => (bool) $u->lleva_encargos,
            'acceso_encargos'     => (bool) $u->acceso_encargos,
            'revisa_encargos'     => (bool) $u->revisa_encargos,
            'encargo_revision_dias' => $u->encargo_revision_dias,
            've_todas_ordenes'    => (bool) $u->ve_todas_ordenes,
            'ordenes_solo_suyas'  => (bool) ($u->ordenes_solo_suyas ?? false),
            'puede_fv2_sin_iva'   => (bool) $u->puede_fv2_sin_iva,
            'tienda_default_id'   => $u->tienda_default_id,
            'tienda_default'      => $u->relationLoaded('tiendaDefault') ? $u->tiendaDefault : null,
            'activo'              => (bool) $u->activo,
            'created_at'          => $u->created_at,
            // Cómo le va en el taller. Va aquí para que al buscar a alguien se
            // vea de una su puntuación y se sepa a quién conviene darle trabajo.
            'desempeno'           => $u->pasos_taller === null ? null : [
                'pasos'            => (int) $u->pasos_taller,
                'calificaciones'   => (int) $u->calificaciones_taller,
                'calidad_promedio' => $u->calidad_promedio !== null ? round((float) $u->calidad_promedio, 2) : null,
                'horas_totales'    => round((float) ($u->horas_taller ?? 0), 2),
            ],
        ];
    }

    /**
     * Los números del taller, resueltos en la misma consulta.
     *
     * Calcularlos usuario por usuario dispararía veinte consultas por página
     * sólo para pintar unas estrellas.
     */
    private function conDesempeno($query)
    {
        return $query
            ->withCount([
                'participacionesPaso as pasos_taller',
                'participacionesPaso as calificaciones_taller' => fn ($q) => $q->whereNotNull('calidad'),
            ])
            ->withAvg(['participacionesPaso as calidad_promedio' => fn ($q) => $q->whereNotNull('calidad')], 'calidad')
            ->withSum('participacionesPaso as horas_taller', 'horas');
    }

    public function index(Request $request)
    {
        $query = $this->conDesempeno(
            Usuario::with(['tiendaDefault:id,nombre,ciudad', 'rolAsignado', ...(InvitarCuenta::disponible() ? ['invitacionViva'] : [])])
        );

        // Un rol creado por la empresa ("Gerente") guarda en `rol` la palabra del
        // rol en que se basa: se busca también por el suyo.
        if ($rol = $request->query('rol')) {
            $query->where(fn ($q) => $q->where('rol', $rol)->orWhereHas('rolAsignado', fn ($r) => $r->where('clave', $rol)));
        }

        // La pantalla ofrecía tienda y estado, pero aquí no se miraban y salían
        // todos (2026-12-30).
        if ($tienda = $request->query('tienda_id')) {
            $query->where('tienda_default_id', $tienda);
        }
        if (in_array($request->query('estado'), ['0', '1'], true)) {
            $query->where('activo', $request->query('estado') === '1');
        }

        if ($search = $request->query('search')) {
            \App\Support\BuscarPorPalabras::en($query, (string) $search, ['nombre', 'email']);
        }

        return response()->json(
            $query->orderBy('nombre')->paginate(20)->through(fn($u) => $this->comoJson($u))
        );
    }

    public function show($id)
    {
        $usuario = $this->conDesempeno(
            Usuario::with(['tiendaDefault:id,nombre,ciudad', 'rolAsignado'])
        )->findOrFail($id);

        return response()->json($this->comoJson($usuario));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'nombre'            => 'required|string|max:100',
            // Quien no usa el programa no lleva correo ni contraseña: no
            // tiene con qué iniciar sesión, y pedírselos obligaría a
            // inventarle un correo falso a cada persona de fábrica.
            'no_usa_programa'   => 'boolean',
            'email'             => 'required_if:no_usa_programa,false,0|nullable|email|unique:usuarios,email',
            // Invitado por correo, la contraseña la pone la persona (InvitarCuenta).
            'invitar'           => 'boolean',
            'password'          => [Rule::requiredIf(fn () => ! $request->boolean('no_usa_programa') && ! $request->boolean('invitar')), 'nullable', 'string', 'min:8', 'confirmed'],
            'cedula'            => 'nullable|string|max:20|unique:usuarios,cedula',
            'apto_comisiones'   => 'boolean',
            'apto_compartir_ventas' => 'boolean',
            'apto_produccion'   => 'boolean',
            'periodicidad'      => ['nullable', Rule::in(['diario', 'semanal', 'quincenal', '20_dias', 'mensual'])],
            'nomina_sueldo_id'  => 'nullable|exists:nomina_sueldos,id',
            'rol_id'              => ['required', 'exists:roles,id'],
            'facturacion'         => 'boolean',
            // Vendedor por su cuenta: no pertenece a ninguna tienda
            'independiente'       => 'boolean',
            'notif_asignar_fecha' => 'boolean',
            'notif_stock'         => 'boolean',
            'acceso_redes'        => 'boolean',
            'acceso_comisiones'   => 'boolean',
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
            'acceso_compras'      => 'boolean',
            'lleva_encargos'      => 'boolean',
            'acceso_encargos'     => 'boolean',
            'revisa_encargos'     => 'boolean',
            'encargo_revision_dias' => 'nullable|integer|min:1|max:730',
            've_todas_ordenes'    => 'boolean',
            'ordenes_solo_suyas'  => 'boolean',
            'puede_fv2_sin_iva'   => 'boolean',
            'tienda_default_id' => [
                // Un independiente no elige tienda: se le asigna la sede propia.
                // Un supervisor tampoco es obligatorio: varios son jefes que no
                // pertenecen a ninguna tienda en particular, y forzarles una
                // los metía de cabeza extra en el reparto del 5% de almacén de
                // esa tienda, diluyendo lo que le tocaba a cada vendedor real.
                // Solo el arquetipo "vendedor" la necesita de verdad.
                Rule::requiredIf(function () use ($request) {
                    $arquetipo = Rol::find($request->input('rol_id'))?->arquetipo;
                    return $arquetipo === 'vendedor' && ! $request->boolean('independiente');
                }),
                'nullable',
                'exists:tiendas,id',
            ],
        ], [
            'nombre.required'            => 'El nombre es obligatorio.',
            'nombre.max'                 => 'El nombre no puede tener más de 100 caracteres.',
            'email.required'             => 'El email es obligatorio.',
            'email.email'                => 'El email debe ser una dirección válida.',
            'email.unique'               => 'Este email ya está registrado.',
            'password.required'          => 'La contraseña es obligatoria.',
            'password.min'               => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed'         => 'Las contraseñas no coinciden.',
            'rol_id.required'            => 'El rol es obligatorio.',
            'rol_id.exists'              => 'El rol no es válido.',
            'tienda_default_id.required' => 'La tienda predeterminada es obligatoria.',
            'tienda_default_id.exists'   => 'La tienda seleccionada no existe.',
        ]);

        $rolNuevo  = Rol::findOrFail($data['rol_id']);
        $arquetipo = $rolNuevo->arquetipo;

        // Rangos: un supervisor crea trabajadores, pero no supervisores.
        if (! RangoDeUsuarios::puedeDarRol($request->user(), $rolNuevo)) {
            return response()->json(['message' => 'Un rol de tipo supervisor solo lo da el super admin.'], 403);
        }
        if ($porQue = QuienCambiaElSueldo::porQueNo($request->user(), null, $data)) {
            return response()->json(['message' => $porQue], 403);
        }

        // Va por su cuenta quien vende: un vendedor, o un supervisor que además
        // vende (Henry lleva el taller y vende por su cuenta). Un conductor o
        // alguien de fábrica independiente no significa nada.
        $independiente = Usuario::puedeSerIndependiente($arquetipo) && $request->boolean('independiente');

        $noUsaPrograma = $request->boolean('no_usa_programa');
        // Crear a alguien que entra es darle permisos: con una sesión ajena
        // abierta bastaba crearse una cuenta para no necesitar esa sesión.
        if (! $noUsaPrograma) ClaveReciente::exigir($request);
        $invitar = ! $noUsaPrograma && $request->boolean('invitar') && InvitarCuenta::disponible();
        abort_if(! $noUsaPrograma && ! $invitar && empty($data['password']), 422, 'La contraseña es obligatoria.');

        $usuario = Usuario::create([
            'nombre'              => $data['nombre'],
            'cedula'              => $data['cedula'] ?? null,
            // El de fábrica queda sin credenciales: el login busca por correo,
            // así que sin correo no hay forma de que entre ni por accidente.
            'email'               => $noUsaPrograma ? null : $data['email'],
            // Invitado: una que nadie conoce, hasta que acepte.
            'password'            => $noUsaPrograma ? null : Hash::make($invitar ? Str::random(40) : $data['password']),
            'no_usa_programa'     => $noUsaPrograma,
            // Quien no usa el programa no hace ventas: no puede ser apto.
            'apto_comisiones'     => ! $noUsaPrograma && $request->boolean('apto_comisiones'),
            // Ayudar a cerrar una venta sí lo puede hacer quien no entra al
            // programa: no la registra él, solo se comparte con él.
            ...(\App\Support\Esquema::columna('usuarios', 'apto_compartir_ventas')
                ? ['apto_compartir_ventas' => $request->boolean('apto_compartir_ventas')] : []),
            // La gente de fábrica ES el taller: se marca sola, para que no haya
            // que acordarse y para que salga de una al cerrar un paso.
            'apto_produccion'     => $noUsaPrograma || $request->boolean('apto_produccion'),
            'periodicidad'        => $data['periodicidad'] ?? 'quincenal',
            'nomina_sueldo_id'    => $data['nomina_sueldo_id'] ?? null,
            'rol_id'              => $data['rol_id'],
            'independiente'       => $independiente,
            'notif_asignar_fecha' => $request->boolean('notif_asignar_fecha'),
            'notif_stock'         => $request->boolean('notif_stock'),
            // Los módulos y su configuración los pone modulosAlCrear: los trae
            // el rol, con lo que se le agregue o quite a esta persona.
            // Que responda por herramientas vale para cualquiera: el de los
            // taladros suele ser justo el que no entra al programa.
            'lleva_encargos'      => $request->boolean('lleva_encargos'),
            'encargo_revision_dias' => $data['encargo_revision_dias'] ?? null,
            'tienda_default_id'   => $independiente
                ? Tienda::sedeIndependientes()?->id
                : ($data['tienda_default_id'] ?? null),
            'activo'              => true,
        ] + $this->modulosAlCrear($request, $rolNuevo, $noUsaPrograma));

        RangoDeUsuarios::anotar($request->user(), $usuario,
            $this->diferencias(array_map(fn () => null, $this->permisosDe($usuario)), array_filter($this->permisosDe($usuario))));

        $aviso = $invitar ? $this->mandarInvitacion($request, $usuario) : null;

        return response()->json($this->comoJson($usuario->load(['rolAsignado'])) + ($aviso ? ['invitacion_fallo' => $aviso] : []), 201);
    }

    /**
     * Los módulos de alguien nuevo: los de su rol, con lo que la pantalla le
     * agregue o le quite (se guarda solo la diferencia, en
     * `modulos_ajustados`). Si la pantalla no manda nada (app vieja), los del
     * rol. Quien no usa el programa no lleva ninguno, y sin ajustes: el día
     * que se le dé cuenta, arranca con los de su rol.
     */
    private function modulosAlCrear(Request $request, ?Rol $rol, bool $noUsaPrograma): array
    {
        $delRol = ModulosDeVenta::delRol($rol, $rol?->rolEnElCodigo());
        $ajustes = $noUsaPrograma ? [] : ModulosDeVenta::ajustesPara($delRol, $this->modulosPedidos($request));
        $out = $noUsaPrograma
            ? array_fill_keys(ModulosDeVenta::columnas(), false)
            : ModulosDeVenta::quedan($delRol, $ajustes);
        if (Esquema::columna('usuarios', 'modulos_ajustados')) {
            $out['modulos_ajustados'] = $ajustes ?: null;
        }

        return $out;
    }

    /**
     * Los módulos que pide la pantalla, columna => bool (solo los que mandó).
     * Traslado (fase 7): si no lo manda (app vieja), lo trae quien trae
     * Surtir, como era antes. Quien hace las revisiones de Encargos tiene que
     * poder abrir el módulo.
     */
    private function modulosPedidos(Request $request, bool $yaRevisa = false): array
    {
        $pide = collect(ModulosDeVenta::columnas())
            ->filter(fn ($c) => $request->has($c))
            ->mapWithKeys(fn ($c) => [$c => $request->boolean($c)])
            ->all();
        if (! $request->route('id') && isset($pide['acceso_surtir']) && ! isset($pide['acceso_traslado'])
            && Esquema::columna('usuarios', 'acceso_traslado')) {
            $pide['acceso_traslado'] = $pide['acceso_surtir'];
        }
        if ($request->boolean('revisa_encargos', $yaRevisa) && Esquema::columna('usuarios', 'acceso_encargos')) {
            $pide['acceso_encargos'] = true;
        }

        return $pide;
    }

    public function update(Request $request, $id)
    {
        $usuario = Usuario::findOrFail($id);

        $data = $request->validate([
            'nombre'            => 'sometimes|string|max:100',
            'email'             => ['sometimes', 'nullable', 'email', Rule::unique('usuarios', 'email')->ignore($usuario->id)],
            'cedula'            => ['sometimes', 'nullable', 'string', 'max:20', Rule::unique('usuarios', 'cedula')->ignore($usuario->id)],
            'telefono'          => ['sometimes', 'nullable', 'string', 'max:30', MisDatosController::telefono()],
            // Un trabajador de fábrica al que ahora sí se le va a dar acceso:
            // hay que poderle poner correo y contraseña sin volver a crearlo,
            // porque toda su historia —nómina, pasos, calificaciones— cuelga
            // de este mismo registro.
            'no_usa_programa'   => 'sometimes|boolean',
            'password'          => 'sometimes|nullable|string|min:8|confirmed',
            'invitar'           => 'sometimes|boolean',
            'apto_comisiones'   => 'nullable|boolean',
            'apto_compartir_ventas' => 'nullable|boolean',
            'apto_produccion'   => 'nullable|boolean',
            'periodicidad'      => ['sometimes', 'required', Rule::in(['diario', 'semanal', 'quincenal', '20_dias', 'mensual'])],
            'nomina_sueldo_id'  => 'sometimes|nullable|exists:nomina_sueldos,id',
            'rol_id'              => ['sometimes', 'exists:roles,id'],
            'facturacion'         => 'nullable|boolean',
            'independiente'       => 'nullable|boolean',
            'notif_asignar_fecha' => 'nullable|boolean',
            'notif_stock'         => 'nullable|boolean',
            'acceso_redes'        => 'nullable|boolean',
            'acceso_comisiones'   => 'nullable|boolean',
            'acceso_reglas_comision' => 'nullable|boolean',
            'recarga_telas'       => 'nullable|boolean',
            'acceso_telas'        => 'nullable|boolean',
            'acceso_surtir'       => 'nullable|boolean',
            'acceso_costos'       => 'nullable|boolean',
            'acceso_proveedores'  => 'nullable|boolean',
            'acceso_despacho'     => 'nullable|boolean',
            'acceso_entregas'     => 'nullable|boolean',
            'acceso_produccion'   => 'nullable|boolean',
            'gestiona_produccion' => 'nullable|boolean',
            'acceso_reserva'      => 'nullable|boolean',
            'acceso_nomina'       => 'nullable|boolean',
            'acceso_finanzas'     => 'nullable|boolean',
            'acceso_compras'      => 'nullable|boolean',
            'acceso_nueva_orden'     => 'nullable|boolean',
            'acceso_ordenes'         => 'nullable|boolean',
            'acceso_clientes'        => 'nullable|boolean',
            'acceso_cotizaciones'    => 'nullable|boolean',
            'acceso_caja'            => 'nullable|boolean',
            'acceso_consultas_costo' => 'nullable|boolean',
            'acceso_estadisticas'    => 'nullable|boolean',
            'acceso_traslado'        => 'nullable|boolean',
            'asigna_fechas'          => 'nullable|boolean',
            'edita_catalogo'         => 'nullable|boolean',
            'edita_prefabricados'    => 'nullable|boolean',
            'acceso_inventario'      => 'nullable|boolean',
            'crea_productos'         => 'nullable|boolean',
            'edita_reserva'          => 'nullable|boolean',
            've_todas_ordenes'    => 'nullable|boolean',
            'ordenes_solo_suyas'  => 'nullable|boolean',
            'puede_fv2_sin_iva'   => 'nullable|boolean',
            'tienda_default_id'   => 'sometimes|nullable|exists:tiendas,id',
        ], [
            'nombre.max'               => 'El nombre no puede tener más de 100 caracteres.',
            'email.email'              => 'El email debe ser una dirección válida.',
            'email.unique'             => 'Este email ya está registrado.',
            'cedula.unique'            => 'Ese documento ya lo tiene otra persona.',
            'rol_id.exists'            => 'El rol no es válido.',
            'tienda_default_id.exists' => 'La tienda seleccionada no existe.',
        ]);

        $arquetipoFinal = isset($data['rol_id'])
            ? Rol::findOrFail($data['rol_id'])->arquetipo
            : $usuario->rolAsignado?->arquetipo;

        // ── Rangos (RangoDeUsuarios): quién le puede cambiar qué a quién ──
        $quien = $request->user();
        $pedidos = collect(RangoDeUsuarios::PERMISOS)
            ->filter(fn ($c) => $request->has($c))
            ->mapWithKeys(fn ($c) => [$c => $c === 'rol_id' ? $request->input($c) : $request->boolean($c)])
            ->all();
        $cambiosDePermiso = RangoDeUsuarios::cambios($usuario, $pedidos);
        // El correo es con lo que se entra: cambiárselo a alguien por uno propio
        // es entrar como él con Google. Y "no usa el programa" lo deja por
        // fuera. Los dos pesan lo mismo que la contraseña (auditoría de
        // seguridad, 2026-12-24: un supervisor quedaba de super admin así).
        $correoNuevo = array_key_exists('email', $data)
            && mb_strtolower(trim((string) $data['email'])) !== mb_strtolower(trim((string) $usuario->email));
        $claveNueva   = ! empty($data['password']);
        $cambiaElUso  = $request->has('no_usa_programa')
            && $request->boolean('no_usa_programa') !== (bool) $usuario->no_usa_programa;
        $tocaPermisos = $cambiosDePermiso || $claveNueva || $correoNuevo || $cambiaElUso;
        if ($tocaPermisos && ($porQue = RangoDeUsuarios::porQueNoPuede($quien, $usuario))) {
            return response()->json(['message' => $porQue], 403);
        }
        if ($cambiosDePermiso && $quien->id === $usuario->id && ! RangoDeUsuarios::puedeCambiarseLoSuyo($quien)) {
            return response()->json(['message' => 'Nadie se cambia sus propios permisos: te los cambia el super admin.'], 403);
        }
        if (isset($cambiosDePermiso['rol_id']) && ! RangoDeUsuarios::puedeDarRol($quien, Rol::find($data['rol_id']))) {
            return response()->json(['message' => 'Un rol de tipo supervisor solo lo da el super admin.'], 403);
        }
        if ($porQue = QuienCambiaElSueldo::porQueNo($quien, $usuario, $data)) {
            return response()->json(['message' => $porQue], 403);
        }
        // La marca de super admin: la pone o la quita solo un super admin, y
        // nunca se queda la empresa sin ninguno.
        unset($data['es_super_admin']);
        if (isset($cambiosDePermiso['es_super_admin'])) {
            if (! RangoDeUsuarios::esSuperAdmin($quien)) {
                return response()->json(['message' => 'Solo un super admin nombra o quita a otro super admin.'], 403);
            }
            if (! $request->boolean('es_super_admin') && RangoDeUsuarios::superAdmins()->count() <= 1) {
                return response()->json(['message' => 'Es el único super admin: nombra otro antes de quitarle la marca.'], 422);
            }
            $data['es_super_admin'] = $request->boolean('es_super_admin');
        }
        // Rol, permisos, correo o contraseña: otra vez la contraseña de quien lo
        // cambia. Los demás datos de la ficha no la piden.
        if ($tocaPermisos) ClaveReciente::exigir($request);
        // Un super admin que no puede entrar sería una empresa sin quien reparta
        // los permisos: primero se le quita la marca.
        if ($cambiaElUso && $request->boolean('no_usa_programa')
            && ($data['es_super_admin'] ?? RangoDeUsuarios::esSuperAdmin($usuario))) {
            return response()->json(['message' => 'Es super admin: quítale primero esa marca para dejarlo sin el programa.'], 422);
        }

        if ($request->has('notif_asignar_fecha')) {
            $data['notif_asignar_fecha'] = $request->boolean('notif_asignar_fecha');
        }
        if ($request->has('notif_stock')) {
            $data['notif_stock'] = $request->boolean('notif_stock');
        }
        if (! Esquema::columna('usuarios', 'telefono')) unset($data['telefono']);
        unset($data['invitar']);
        $invitar = false;
        // ── Pasar de "no usa el programa" a que sí lo use, y al revés ──────
        if ($request->has('no_usa_programa')) {
            $ahoraNoUsa = $request->boolean('no_usa_programa');
            $data['no_usa_programa'] = $ahoraNoUsa;

            if (! $ahoraNoUsa) {
                // Va a entrar al programa: sin correo y contraseña no tiene con
                // qué. Se piden solo si no los tiene ya, para no obligar a
                // reescribirlos cada vez que se guarda la ficha.
                $correo = $data['email'] ?? $usuario->email;
                if (! $correo) {
                    return response()->json([
                        'message' => 'Para que use el programa hay que darle un correo.',
                        'errors'  => ['email' => ['Escribe el correo con el que va a entrar.']],
                    ], 422);
                }
                // Invitado, la contraseña la pone la persona al aceptar.
                if ($cambiaElUso && $request->boolean('invitar') && InvitarCuenta::disponible()) {
                    $data['password'] = Str::random(40);
                    $invitar = true;
                }
                if (empty($data['password']) && ! $usuario->password) {
                    return response()->json([
                        'message' => 'Para que use el programa hay que ponerle una contraseña.',
                        'errors'  => ['password' => ['Escribe la contraseña con la que va a entrar.']],
                    ], 422);
                }
                $data['email'] = $correo;
            } else {
                // Deja de usarlo: se le suelta el correo —para que no bloquee a
                // otro— y se le cierran las sesiones abiertas. La contraseña se
                // deja como está; sin correo no hay por dónde entrar.
                $data['email'] = null;
            }
        }

        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        // "Reglas de comisión" mueve la plata de todos (dueño, 2026-10-27: un
        // permiso aparte). No lo puede dar cualquier supervisor —se lo daría a
        // sí mismo—: solo quien ya lo tiene. El primero, mientras nadie lo
        // tenga, lo da un supervisor con acceso a Comisiones.
        unset($data['acceso_reglas_comision']);
        if ($request->has('acceso_reglas_comision')
            && \App\Support\Esquema::columna('usuarios', 'acceso_reglas_comision')
            && $request->boolean('acceso_reglas_comision') !== (bool) $usuario->acceso_reglas_comision) {
            $quien = $request->user();
            $nadieLoTiene = ! Usuario::where('acceso_reglas_comision', true)->exists();
            $puedeDarlo = $quien->acceso_reglas_comision
                || ($nadieLoTiene && $quien->rol === 'supervisor' && $quien->acceso_comisiones);
            if (! $puedeDarlo) {
                return response()->json(['message' => 'El permiso "Reglas de bonificación" solo lo da o lo quita quien ya lo tiene.'], 403);
            }
            $data['acceso_reglas_comision'] = $request->boolean('acceso_reglas_comision');
        }
        // Los módulos que trae el rol: lo que pide la pantalla se guarda como
        // ajuste encima del rol (solo lo que difiere), y las columnas quedan
        // con el resultado. Si cambió el rol y no mandan módulos, sigue al rol
        // nuevo con los ajustes que ya tenía.
        foreach (array_keys(ModulosDeVenta::TODOS) as $c) {
            unset($data[$c]);
        }
        $pedidosModulos = $this->modulosPedidos($request, (bool) $usuario->revisa_encargos);
        if ($data['no_usa_programa'] ?? $usuario->no_usa_programa) {
            // Sin programa no hay módulos, ni ajustes que recordar: si mañana
            // entra, arranca con los de su rol.
            $data += array_fill_keys(ModulosDeVenta::columnas(), false);
            if (Esquema::columna('usuarios', 'modulos_ajustados')) {
                $data['modulos_ajustados'] = null;
            }
        } elseif (Esquema::columna('usuarios', 'modulos_ajustados')) {
            $rolFinal = isset($data['rol_id']) ? Rol::find($data['rol_id']) : $usuario->rolAsignado;
            $delRol   = ModulosDeVenta::delRol($rolFinal, $rolFinal?->rolEnElCodigo() ?? $usuario->rol);
            // Lo suyo de antes sale de sus columnas contra el rol que tenía.
            $suyos    = ModulosDeVenta::ajustesDe($usuario, ModulosDeVenta::delRol($usuario->rolAsignado, $usuario->rol));
            $ajustes  = $pedidosModulos
                ? ModulosDeVenta::ajustesPara($delRol, $pedidosModulos + ModulosDeVenta::quedan($delRol, $suyos))
                : $suyos;
            $data['modulos_ajustados'] = $ajustes ?: null;
            $data += ModulosDeVenta::quedan($delRol, $ajustes);
        } else {
            $data += $pedidosModulos;
        }
        if ($request->has('lleva_encargos')) {
            $data['lleva_encargos'] = $request->boolean('lleva_encargos');
        }
        if ($request->has('revisa_encargos') || $request->has('acceso_encargos')) {
            // Se mira lo que va a quedar, no lo que era: si en este mismo
            // guardado se le está quitando el acceso al programa, no tiene
            // sentido dejarle permisos sobre el módulo. Ver el módulo
            // (acceso_encargos) ya quedó arriba, en modulosPedidos.
            $data['revisa_encargos'] = ! ($data['no_usa_programa'] ?? (bool) $usuario->no_usa_programa)
                && $request->boolean('revisa_encargos', (bool) $usuario->revisa_encargos);
        }
        // Se respeta lo que ya es: quien no usa el programa nunca puede ser
        // apto para comisiones, porque no hace ventas.
        if ($request->has('apto_comisiones')) {
            $data['apto_comisiones'] = ! $usuario->no_usa_programa && $request->boolean('apto_comisiones');
        }
        if (! \App\Support\Esquema::columna('usuarios', 'apto_compartir_ventas')) {
            unset($data['apto_compartir_ventas']);
        } elseif ($request->has('apto_compartir_ventas')) {
            $data['apto_compartir_ventas'] = $request->boolean('apto_compartir_ventas');
        }
        if ($request->has('apto_produccion')) {
            // A quien no usa el programa no se le puede quitar: es del taller.
            $data['apto_produccion'] = $usuario->no_usa_programa || $request->boolean('apto_produccion');
        }

        if ($request->has('independiente')) {
            $data['independiente'] = Usuario::puedeSerIndependiente($arquetipoFinal) && $request->boolean('independiente');
        }

        // Al pasar a un arquetipo que nunca elige tienda (taller/despachador/
        // conductor), se limpia la que tuviera. Supervisor y vendedor sí
        // pueden conservarla (para supervisor es opcional, no forzada).
        if (isset($data['rol_id']) && in_array($arquetipoFinal, ['taller', 'despachador', 'conductor'])) {
            $data['tienda_default_id'] = null;
        }

        // Al volverlo independiente pasa a la sede propia: deja de pertenecer a
        // una tienda. Al dejar de serlo hay que volver a asignarle una —salvo
        // que pase a un oficio que no tiene tienda (taller, conductor...),
        // donde no hay ninguna que elegir—.
        $independienteFinal = $data['independiente'] ?? (bool) $usuario->independiente;
        $sinTienda = in_array($arquetipoFinal, ['taller', 'despachador', 'conductor'], true);
        if ($independienteFinal) {
            $data['tienda_default_id'] = Tienda::sedeIndependientes()?->id;
        } elseif ($usuario->independiente && ! $independienteFinal && empty($data['tienda_default_id']) && ! $sinTienda) {
            return response()->json([
                'message' => 'Si deja de ser independiente hay que asignarle una tienda.',
                'errors'  => ['tienda_default_id' => ['Elige la tienda a la que queda asignado.']],
            ], 422);
        }

        $sedeAntes = $usuario->tienda_default_id ? (int) $usuario->tienda_default_id : null;

        $permisosAntes = $this->permisosDe($usuario);
        $yaEntraba     = filled($usuario->email);
        $usuario->update($data);
        // Correo o contraseña nuevos, o ya no usa el programa: lo que estuviera
        // abierto con lo de antes se cierra (menos la sesión de quien se lo
        // cambia a sí mismo).
        if ($correoNuevo || $claveNueva || ($cambiaElUso && $data['no_usa_programa'])) {
            $usuario->cortarAccesos($quien->id === $usuario->id ? $quien->currentAccessToken() : null, $correoNuevo);
            // Si apenas se le está dando cuenta, no hay nada que advertirle.
            if ($yaEntraba) {
                $this->avisarCuentaCambiada($quien, $usuario, $correoNuevo, $claveNueva);
            }
        }
        RangoDeUsuarios::anotar($quien, $usuario, $this->diferencias($permisosAntes, $this->permisosDe($usuario->fresh())));
        RangoDeUsuarios::olvidar();

        // Cambió de tienda: si estaba en el equipo de comisiones de la que
        // deja, se traslada solo (ver ComisionController::trasladarPorCambioDeSede).
        // Antes había que acordarse de hacerlo a mano en Comisiones.
        $sedeAhora = $usuario->tienda_default_id ? (int) $usuario->tienda_default_id : null;
        $traslado  = null;
        if ($sedeAntes !== $sedeAhora) {
            try {
                $traslado = ComisionController::trasladarPorCambioDeSede($usuario, $sedeAntes, $sedeAhora);
            } catch (\Throwable $e) {
                // El perfil ya quedó cambiado; lo de comisiones se puede
                // registrar a mano desde Reemplazos si esto falla.
                \Log::warning('[DECASA] No se pudo trasladar en bonificaciones al cambiar de sede', [
                    'usuario' => $usuario->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        $usuario->load(['tiendaDefault:id,nombre,ciudad', 'rolAsignado']);

        $fallo = $invitar ? $this->mandarInvitacion($request, $usuario) : null;
        $json  = $this->comoJson($usuario);
        if ($fallo) $json['invitacion_fallo'] = $fallo;
        if ($traslado) {
            $json['traslado_comisiones'] = $traslado;
        }

        return response()->json($json);
    }

    /**
     * Le manda la invitación a quien se le acaba de dar cuenta. Si el correo no
     * sale, la persona ya quedó creada: se dice por qué y se reenvía en su ficha.
     */
    private function mandarInvitacion(Request $request, Usuario $a): ?string
    {
        try {
            InvitarCuenta::invitar($a, $a->email, $request->user(), AnexoGarantiaController::baseApp($request));

            return null;
        } catch (\Throwable $e) {
            report($e);

            return "{$a->nombre} quedó guardado, pero no salió el correo a {$a->email}. Revísalo y reenvíale la invitación desde su ficha.";
        }
    }

    /**
     * Le avisa a la persona que otro le cambió con qué entra. Si no fue de
     * acuerdo con ella, que se entere en el celular ese mismo momento.
     */
    private function avisarCuentaCambiada(Usuario $quien, Usuario $a, bool $correo, bool $clave): void
    {
        if ($quien->id === $a->id || $a->no_usa_programa || ! ($correo || $clave)) return;

        $que = $correo && $clave ? 'el correo y la contraseña' : ($correo ? 'el correo' : 'la contraseña');
        try {
            NotificacionService::crear(
                'cuenta_cambiada',
                'Cambiaron con qué entras al programa',
                "{$quien->nombre} te cambió {$que}. Si no lo sabías, avísale al super admin.",
                [],
                $a->id,
                true,
            );
        } catch (\Throwable $e) {
            \Log::warning('[seguridad] No se pudo avisar el cambio de cuenta', ['usuario' => $a->id, 'error' => $e->getMessage()]);
        }
    }

    /** Lo que la ficha le dice a quien mira si no puede cambiar los permisos. */
    private function porQueNoLoCambia(Usuario $quien, Usuario $a): ?string
    {
        if ($quien->id === $a->id) {
            return RangoDeUsuarios::puedeCambiarseLoSuyo($quien)
                ? null : 'Nadie se cambia sus propios permisos: te los cambia el super admin.';
        }

        return RangoDeUsuarios::porQueNoPuede($quien, $a);
    }

    /** Los permisos de alguien tal como están (para el rastro). */
    private function permisosDe(Usuario $u): array
    {
        $out = [];
        foreach (RangoDeUsuarios::PERMISOS as $c) {
            if ($c !== 'rol_id' && ! Esquema::columna('usuarios', $c)) continue;
            $out[$c] = $c === 'rol_id' ? ($u->rol_id ? (int) $u->rol_id : null) : (bool) $u->getAttribute($c);
        }

        return $out;
    }

    private function diferencias(array $antes, array $despues): array
    {
        $out = [];
        foreach ($despues as $c => $v) {
            if (($antes[$c] ?? null) !== $v) $out[$c] = [$antes[$c] ?? null, $v];
        }

        return $out;
    }

    public function toggleActivo($id)
    {
        $usuario = Usuario::findOrFail($id);

        if ($usuario->id === auth()->id()) {
            abort(403, 'No puedes desactivar tu propia cuenta.');
        }
        if ($porQue = RangoDeUsuarios::porQueNoPuede(auth()->user(), $usuario)) {
            abort(403, $porQue);
        }
        if ($usuario->activo && RangoDeUsuarios::esSuperAdmin($usuario) && RangoDeUsuarios::superAdmins()->count() <= 1) {
            abort(422, 'Es el único super admin: nombra otro antes de desactivarlo.');
        }

        $usuario->activo = !$usuario->activo;
        $usuario->save();
        RangoDeUsuarios::olvidar();

        // Desactivado: se le cierran las sesiones abiertas en todos sus
        // aparatos (antes seguían sirviendo hasta 60 días).
        if (! $usuario->activo) {
            \App\Support\SesionesAbiertas::cerrarTodas($usuario);
        }

        return response()->json([
            'id'     => $usuario->id,
            'activo' => $usuario->activo,
        ]);
    }

    public function resetPassword(Request $request, $id)
    {
        $data = $request->validate([
            'password' => 'required|string|min:8',
        ], [
            'password.required' => 'La contraseña es obligatoria.',
            'password.min'      => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $usuario = Usuario::findOrFail($id);

        // Cambiarle la contraseña a otro es poder entrar como él.
        if ($porQue = RangoDeUsuarios::porQueNoPuede($request->user(), $usuario)) {
            return response()->json(['message' => $porQue], 403);
        }

        $usuario->update([
            'password' => Hash::make($data['password']),
        ]);

        // Si se le cambia la contraseña porque alguien más la sabía, la
        // sesión de ese otro tiene que caer también: se cierran todas, y se
        // retira el permiso de abrirla desde otro perfil.
        $yo = $request->user();
        $usuario->cortarAccesos($yo->id === $usuario->id ? $yo->currentAccessToken() : null);
        $this->avisarCuentaCambiada($yo, $usuario, false, true);

        return response()->json(['message' => 'Contraseña actualizada. Se cerraron sus sesiones abiertas.']);
    }

    // GET /api/asesores — lista liviana de vendedores/supervisores activos (para co-vendedor)
    public function asesores(Request $request)
    {
        $yo = $request->user();

        // Uno no sale en su propia lista porque esto nació para compartir una
        // venta, y nadie la comparte consigo mismo.
        //
        // Pero la misma lista arma el equipo de una tienda en comisiones, y
        // ahí sí hay que poder agregarse: Juan David es el único de Tienda
        // Virtual con acceso a comisiones, así que era justo el que no podía
        // meterse a ningún equipo —no se veía en el selector—. Por eso se pide
        // aparte y no se quita el filtro: dejarlo por defecto es lo que impide
        // que una venta se comparta con uno mismo.
        //
        // `con_ayudantes=1` (Nueva orden y Editar orden) trae además a quien no
        // es de ventas pero tiene en su ficha "Apto para ventas" o "Apto para
        // compartir ventas" (usuario, 2026-11-25: conductores y gente del
        // taller que ayudan a cerrar ventas). Cada uno viene con lo que se
        // puede hacer con él: ser el vendedor o solo compartir. Sin el
        // parámetro la lista es la de siempre: la usa el equipo de una tienda
        // en Bonificaciones, y un ayudante no es del equipo de ninguna.
        $conAyudantes = $request->boolean('con_ayudantes');
        $hayCompartir = \App\Support\Esquema::columna('usuarios', 'apto_compartir_ventas');

        return response()->json(
            Usuario::query()
                ->where(function ($q) use ($conAyudantes, $hayCompartir) {
                    $q->whereIn('rol', Usuario::ROLES_DE_VENTA);
                    if ($conAyudantes) {
                        $q->orWhere('apto_comisiones', true)->orWhere('independiente', true);
                        if ($hayCompartir) $q->orWhere('apto_compartir_ventas', true);
                    }
                })
                ->where('activo', true)
                ->when(! $request->boolean('incluirme'), fn ($q) => $q->where('id', '!=', $yo->id))
                ->with('tiendaDefault:id,nombre')
                ->select(array_merge(
                    ['id', 'nombre', 'tienda_default_id', 'independiente', 'rol', 'apto_comisiones'],
                    $hayCompartir ? ['apto_compartir_ventas'] : []
                ))
                ->orderBy('nombre')
                ->get()
                ->map(fn($u) => [
                    'id'     => $u->id,
                    'nombre' => $u->nombre,
                    'tienda' => $u->tiendaDefault?->nombre ?? '—',
                    // Lo necesita la pantalla para saber si puede compartir la
                    // venta con un almacen.
                    'independiente' => (bool) $u->independiente,
                    'puede_vender'    => $u->puedeVender(),
                    'puede_compartir' => $u->puedeCompartirVentas(),
                    // No es de ventas: en bonificaciones no tiene tienda.
                    'ayuda_en_ventas' => $u->ayudaEnVentas(),
                ])
        );
    }
}
