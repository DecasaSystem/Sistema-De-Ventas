<?php

namespace App\Http\Controllers;

use App\Jobs\AvisarAparatoNuevo;
use App\Jobs\AvisarIntentosDeEntrada;
use App\Jobs\EnviarRecuperarClave;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Services\InvitarCuenta;
use App\Services\RecuperarClave;
use App\Services\SegundoPaso;
use App\Support\ClaveReciente;
use App\Support\CuentaDeGoogle;
use App\Support\FrenoDeEntrada;
use App\Support\PaseDeAparato;
use App\Support\SesionesAbiertas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use App\Models\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * Quién puede entrar, se entre como se entre.
     *
     * El trabajador de fábrica se guarda con email y password en null: los
     * whereNotNull dejan dicho que no entra, en vez de depender de que nadie
     * mande null. Vive aparte porque el candado tiene que ser el mismo para la
     * contraseña y para Google — si no, una puerta acaba siendo más ancha que
     * la otra sin que nadie se dé cuenta.
     */
    private function usuarioQuePuedeEntrar(string $email): ?Usuario
    {
        return $this->quienesPuedenEntrar()->where('email', $email)->first();
    }

    /**
     * El mismo candado, para abrir de nuevo la sesión de un perfil alterno:
     * si a esa persona la desactivaron, no vuelve a entrar por la puerta de
     * al lado.
     */
    private function quienesPuedenEntrar()
    {
        return Usuario::query()->puedeEntrar();
    }

    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $usuario = $this->usuarioQuePuedeEntrar($request->email);

        // Freno por cuenta. Por persona y no por lo que se escribió: MySQL toma
        // por el mismo correo uno con tilde o mayúsculas, y cada variante
        // habría estrenado sus cinco intentos. Un aparato donde ya entró lleva
        // su propia cuenta (PaseDeAparato): fallar a propósito desde otro lado
        // no lo deja por fuera.
        $pase  = PaseDeAparato::deLaPeticion($request);
        $llave = match (true) {
            $usuario && $pase && PaseDeAparato::dueno($pase) === (int) $usuario->id => 'pase:' . $pase,
            (bool) $usuario => 'usuario:' . $usuario->id,
            default         => 'correo:' . mb_strtolower(trim($request->email)),
        };
        $freno = FrenoDeEntrada::apartar($llave, $this->huella($usuario));
        if ($freno['espera'] > 0) {
            return $this->queEspere($freno['espera'], 'Demasiados intentos con este correo.');
        }

        // Sin usuario se hace el mismo trabajo: si contestara más rápido, la
        // demora diría qué correos tienen cuenta.
        $acerto = $usuario
            ? Hash::check($request->password, $usuario->password)
            : (Hash::make('nadie') === '');
        if (! $acerto) {
            if ($freno['fallos'] === FrenoDeEntrada::INTENTOS) {
                AvisarIntentosDeEntrada::dispatch($usuario?->id);
            }
            throw ValidationException::withMessages([
                'email' => ['Las credenciales no son correctas.' . FrenoDeEntrada::loQueSigue($freno['fallos'])],
            ]);
        }
        FrenoDeEntrada::soltar($llave);

        return $this->entrar($usuario, $request);
    }

    /** Contraseña o Google correctos: la sesión, o el pedido del código si le toca. */
    private function entrar(Usuario $usuario, Request $request, bool $avisar = true)
    {
        if (SegundoPaso::loPide($usuario, $request)) {
            // 409 y no 200: una app vieja abierta tomaría esto por una sesión.
            return response()->json([
                'message'      => 'Tu cuenta pide además un código. Recarga la página para poder escribirlo.',
                'segundo_paso' => true,
                'reto'         => SegundoPaso::reto($usuario),
                'dias'         => SegundoPaso::DIAS_DE_CONFIANZA,
            ], 409);
        }

        // El correo, para guardar el pase del aparato bajo esa cuenta también con Google.
        return response()->json($this->sesionIniciada($usuario, avisar: $avisar) + ['email' => $usuario->email]);
    }

    /**
     * POST /api/auth/segundo-paso — el código de la app (o uno de respaldo).
     * `reto` es lo que contestó la entrada al acertar la contraseña.
     */
    public function segundoPaso(Request $request)
    {
        $data = $request->validate([
            'reto' => 'required|string|max:2000', 'codigo' => 'required|string|max:20', 'confiar' => 'boolean',
        ]);

        $de      = SegundoPaso::deQuien($data['reto']);
        $usuario = $de ? $this->quienesPuedenEntrar()->find($de['id']) : null;
        // Si mientras tanto le cambiaron la contraseña, la de antes ya no vale.
        if (! $usuario || ! SegundoPaso::activo($usuario) || ! hash_equals(SegundoPaso::huellaDeClave($usuario), $de['huella'])) {
            return response()->json(['message' => 'Se pasó el tiempo. Vuelve a escribir tu correo y contraseña.', 'reto_vencido' => true], 422);
        }

        // El mismo freno de la contraseña, con cupo propio para el aparato conocido.
        $pase  = PaseDeAparato::deLaPeticion($request);
        $llave = 'codigo:' . ($pase && PaseDeAparato::dueno($pase) === (int) $usuario->id ? "pase:{$pase}" : $usuario->id);
        $freno = FrenoDeEntrada::apartar($llave, $this->huella($usuario));
        if ($freno['espera'] > 0) {
            return $this->queEspere($freno['espera'], 'Demasiados intentos con el código.');
        }
        $cual = SegundoPaso::revisar($usuario, $data['codigo']);
        if (! $cual) {
            if ($freno['fallos'] === FrenoDeEntrada::INTENTOS) AvisarIntentosDeEntrada::dispatch($usuario->id, true);

            return response()->json([
                'message' => 'Ese código no es o ya se usó. Escribe el que muestra la app en este momento.' . FrenoDeEntrada::loQueSigue($freno['fallos']),
            ], 422);
        }
        FrenoDeEntrada::soltar($llave);

        if ($cual === 'respaldo') {
            $quedan = SegundoPaso::quedan($usuario);
            NotificacionService::crear('cuenta_cambiada', 'Entraron con un código de respaldo',
                'Entraron a tu cuenta con uno de tus códigos de respaldo' . ($quedan ? "; te quedan {$quedan}" : ' y era el último: saca otros en Configuración → Seguridad')
                    . '. Si no fuiste tú, cambia la contraseña ya.', [], $usuario->id, true);
        }

        return response()->json($this->sesionIniciada($usuario)
            + ['email' => $usuario->email, 'confianza' => ($data['confiar'] ?? false) ? SegundoPaso::confiar($usuario) : null]);
    }

    /** Cambia cuando cambia la contraseña: con una nueva, el freno empieza de cero. */
    private function huella(?Usuario $u): string
    {
        return $u ? substr(hash('sha256', (string) $u->password), 0, 12) : '';
    }

    private function queEspere(int $segundos, string $porQue)
    {
        return response()->json([
            'message' => $porQue . ' Espera ' . FrenoDeEntrada::enPalabras($segundos) . ' y vuelve a intentar.',
            'espera'  => $segundos,
        ], 429, ['Retry-After' => $segundos]);
    }

    /**
     * POST /api/auth/google
     *
     * Entrar con Google. Llega el ID token que devuelve el botón de Google y
     * se comprueba contra Google mismo: así la app no tiene que guardar ningún
     * secreto ni fiarse de lo que diga el navegador.
     *
     * NO crea cuentas. Aquí adentro hay caja, nómina y costos: se entra sólo
     * si ese correo ya es un usuario del sistema, con los mismos candados que
     * la contraseña. Tener una cuenta de Google no le abre la puerta a nadie.
     */
    public function loginGoogle(Request $request)
    {
        $request->validate(['credential' => 'required|string']);

        if (! CuentaDeGoogle::configurado()) {
            return response()->json([
                'message' => 'Entrar con Google no está configurado en este servidor.',
            ], 503);
        }

        $datos = CuentaDeGoogle::de($request->input('credential'));
        if (! $datos) {
            return response()->json([
                'message' => 'No se pudo verificar tu cuenta de Google. Intenta de nuevo.',
            ], 401);
        }

        $usuario = $this->usuarioQuePuedeEntrar($datos['email']);
        if (! $usuario) {
            return response()->json([
                'message' => "{$datos['email']} no tiene cuenta en el programa. Pídele al administrador que te la cree o entra con tu contraseña.",
            ], 403);
        }

        // La cuenta de Google queda anotada la primera vez. Si después llega
        // otra distinta con el mismo correo, no entra: un correo que cambió de
        // dueño no puede heredar la sesión del anterior.
        if ($usuario->google_id && $usuario->google_id !== $datos['sub']) {
            return response()->json([
                'message' => 'Este correo ya está enlazado a otra cuenta de Google. Entra con tu contraseña.',
            ], 403);
        }
        if (! $usuario->google_id) {
            $usuario->update(['google_id' => $datos['sub']]);
        }
        // Entró con esa cuenta: el correo es suyo, haya abierto la invitación o no.
        if (InvitarCuenta::disponible() && ! $usuario->correo_confirmado_at) {
            $usuario->forceFill(['correo_confirmado_at' => now()])->save();
            InvitarCuenta::anular($usuario);
        }

        // Con Google también: la app de códigos es aparte de cómo cuida cada
        // quien su cuenta de Google.
        return $this->entrar($usuario, $request);
    }

    /** GET /api/auth/invitaciones/{llave} — a quién y con qué correo invitaron. */
    public function verInvitacion(string $llave)
    {
        $inv = InvitarCuenta::deLlave($llave);
        if (! $inv) return $this->invitacionQueNoSirve();

        return response()->json([
            'nombre'  => $inv->usuario->nombre,
            'correo'  => $inv->correo,
            'empresa' => \App\Support\PlantillasDocumento::empresa()['nombre'],
            'google'  => CuentaDeGoogle::configurado(),
            // Aunque entre con Google: se le vuelve a pedir para lo grave (ClaveReciente).
            'crea_clave' => SesionesAbiertas::esDelicada($inv->usuario),
        ]);
    }

    /** POST /api/auth/invitaciones/{llave} { credential?, password?, password_confirmation? } — una de las dos, o ambas */
    public function aceptarInvitacion(Request $request, string $llave)
    {
        $data = $request->validate([
            'credential' => 'nullable|string|required_without:password',
            'password'   => 'nullable|string|min:8|max:200|confirmed',
        ], [
            'credential.required_without' => 'Entra con Google o escribe tu contraseña.',
            'password.min'                => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed'          => 'Las contraseñas no coinciden.',
        ]);
        $inv = InvitarCuenta::deLlave($llave);
        if (! $inv) return $this->invitacionQueNoSirve();

        if (empty($data['password']) && SesionesAbiertas::esDelicada($inv->usuario)) {
            throw ValidationException::withMessages(['password' => ['Crea también tu contraseña: se te pide para pagar nómina o cambiar permisos.']]);
        }
        $google = null;
        if (! empty($data['credential'])) {
            $google = CuentaDeGoogle::de($data['credential']);
            if (! $google) return response()->json(['message' => 'No se pudo verificar tu cuenta de Google. Intenta de nuevo.'], 422);
        }
        $usuario = InvitarCuenta::aceptar($inv, $google, $data['password'] ?? null, InvitarCuenta::fuePorCorreo($llave));

        if ($inv->invitado_por_id && $inv->invitado_por_id !== $usuario->id) {
            NotificacionService::crear('cuenta_cambiada', "{$usuario->nombre} aceptó la invitación",
                "Ya entra con {$usuario->email}.", [], $inv->invitado_por_id);
        }

        // La misma puerta de siempre: si tiene el código activado, se lo pide. Sin
        // avisar del aparato nuevo: es su primera entrada y quien invitó ya se enteró.
        return $this->entrar($usuario, $request, avisar: false);
    }

    private function invitacionQueNoSirve()
    {
        return response()->json([
            'message' => 'Este enlace ya no sirve: se usó, se venció o te mandaron otro. Si ya aceptaste, entra como siempre; si no, pide que te inviten de nuevo.',
        ], 410);
    }

    /**
     * POST /api/auth/olvide-clave { email } — le manda el enlace para crear otra.
     * Contesta siempre lo mismo: si no, serviría para saber qué correos tienen cuenta.
     */
    public function olvideClave(Request $request)
    {
        $data = $request->validate(['email' => 'required|email|max:200'], [
            'email.required' => 'Escribe tu correo.', 'email.email' => 'Ese correo no está bien escrito.',
        ]);
        EnviarRecuperarClave::dispatch(trim($data['email']));

        return response()->json(['message' => 'Si ese correo tiene cuenta, en unos minutos le llega el enlace.', 'minutos' => RecuperarClave::MINUTOS]);
    }

    /** POST /api/auth/nueva-clave/ver { llave } — de quién es. En el cuerpo y no en la dirección: esa queda en los registros. */
    public function verNuevaClave(Request $request)
    {
        $u = RecuperarClave::deQuien($request->validate(['llave' => 'required|string|max:200'])['llave']);

        return $u ? response()->json(['nombre' => $u->nombre, 'correo' => $u->email]) : $this->enlaceDeClaveQueNoSirve();
    }

    /** POST /api/auth/nueva-clave { llave, password, password_confirmation } — la cambia y entra. */
    public function nuevaClave(Request $request)
    {
        $data = $request->validate([
            'llave' => 'required|string|max:200', 'password' => 'required|string|min:8|max:200|confirmed',
        ], [
            'password.required'  => 'Escribe tu contraseña nueva.',
            'password.min'       => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
        ]);
        $u = RecuperarClave::cambiar($data['llave'], $data['password']);
        if (! $u) return $this->enlaceDeClaveQueNoSirve();

        NotificacionService::crear('cuenta_cambiada', 'Cambiaste tu contraseña',
            'Se cambió con el enlace que llegó a tu correo y se cerraron tus demás sesiones. Si no fuiste tú, cámbiala ya en Configuración → Seguridad y revisa quién entra a ese correo.',
            [], $u->id, true);

        // La misma puerta de siempre: a quien tiene el código activado se le pide.
        return $this->entrar($u, $request);
    }

    private function enlaceDeClaveQueNoSirve()
    {
        return response()->json(['message' => 'Este enlace ya no sirve: se usó, se venció o tu contraseña cambió después. Pide otro.'], 410);
    }

    /**
     * Sesión nueva: el token del aparato más quién es y qué puede hacer. El
     * nombre del token es cómo se reconoce el aparato en Mis sesiones;
     * `$desde`, la cuenta que la abrió sola (perfiles alternos).
     */
    private function sesionIniciada(Usuario $usuario, ?string $desde = null, bool $avisar = true): array
    {
        if ($avisar) $this->avisarSiEsNuevo($usuario);

        $aparato = SesionesAbiertas::nombreDelAparato(request()->userAgent())
            . ($desde ? ClaveReciente::ABIERTA_DESDE . $desde : '');

        return array_merge(
            [
                'token' => $usuario->createToken($aparato)->plainTextToken,
                'pase'  => PaseDeAparato::crear($usuario),
            ],
            $this->datosDeSesion($usuario)
        );
    }

    /**
     * Quien maneja plata o permisos entró donde nunca había entrado: se le avisa
     * a la persona y a los super admin. Aquí y no en cada puerta, para que
     * cuente también la sesión que abre sola otra cuenta (perfiles alternos).
     * Por la cola, y si algo falla se entra igual.
     */
    private function avisarSiEsNuevo(Usuario $usuario): void
    {
        if (! SesionesAbiertas::esDelicada($usuario) || PaseDeAparato::conocido($usuario, request())) return;

        try {
            AvisarAparatoNuevo::dispatch($usuario->id, SesionesAbiertas::nombreDelAparato(request()->userAgent()),
                now('America/Bogota')->format('d/m/Y g:i a'));
        } catch (\Throwable $e) {
            \Log::warning('[seguridad] No se pudo avisar el aparato nuevo', ['usuario' => $usuario->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Quién es y qué puede hacer. Lo usan por igual el login con contraseña,
     * el de Google y /auth/me: si cada uno armara su propia lista, entrar por
     * una puerta u otra acabaría dando permisos distintos.
     */
    private function datosDeSesion(Usuario $usuario): array
    {
        return [
            'id'                => $usuario->id,
            'nombre'            => $usuario->nombre,
            'rol'               => $usuario->rol,
            'rol_id'            => $usuario->rol_id,
            'rol_nombre'        => $usuario->rolAsignado?->nombre,
            // Sin esto la pantalla no sabe que alguien es independiente: se
            // quedaba fuera del payload y todo lo que depende de ello —su
            // caja propia, compartir la venta con un almacen— no aparecia.
            'independiente'     => (bool) $usuario->independiente,
            'facturacion'       => (bool) $usuario->facturacion,
            'acceso_redes'       => (bool) $usuario->acceso_redes,
            'acceso_comisiones'  => (bool) $usuario->acceso_comisiones,
            'acceso_reglas_comision' => (bool) ($usuario->acceso_reglas_comision ?? false),
            'recarga_telas'      => (bool) $usuario->recarga_telas,
            'acceso_telas'       => (bool) $usuario->acceso_telas,
            'acceso_surtir'      => (bool) $usuario->acceso_surtir,
            'acceso_traslado'    => $usuario->tienePermiso('acceso_traslado'),
            'acceso_costos'      => (bool) $usuario->acceso_costos,
            'acceso_proveedores' => (bool) $usuario->acceso_proveedores,
            'acceso_despacho'    => (bool) $usuario->acceso_despacho,
            'acceso_entregas'    => (bool) $usuario->acceso_entregas,
            'gestiona_produccion'  => (bool) $usuario->gestiona_produccion,
            'acceso_produccion'  => (bool) $usuario->acceso_produccion,
            'acceso_reserva'     => (bool) $usuario->acceso_reserva,
            'acceso_nomina'      => (bool) $usuario->acceso_nomina,
            'acceso_finanzas'    => (bool) $usuario->acceso_finanzas,
            'acceso_reportes'    => $usuario->veReportes(),
            'paga_comisiones'    => $usuario->tienePermiso('paga_comisiones'),
            'acceso_compras'     => (bool) $usuario->acceso_compras,
            // Rangos: la pantalla muestra lo del super admin (Gestión → Roles,
            // la marca en la ficha). El servidor lo vuelve a mirar siempre.
            'es_super_admin'     => (bool) ($usuario->es_super_admin ?? false),
            'hay_super_admin'    => \App\Support\RangoDeUsuarios::activo(),
            // Código además de la contraseña: si le toca, si lo tiene y cuánto le queda.
            'segundo_paso'       => SegundoPaso::estado($usuario),
            // Permisos especiales (fase 6).
            'asigna_fechas'      => $usuario->tienePermiso('asigna_fechas'),
            'edita_catalogo'     => $usuario->tienePermiso('edita_catalogo'),
            'edita_prefabricados' => $usuario->tienePermiso('edita_prefabricados'),
            'acceso_inventario'   => $usuario->tienePermiso('acceso_inventario'),
            'crea_productos'      => $usuario->tienePermiso('crea_productos'),
            'edita_reserva'       => $usuario->tienePermiso('edita_reserva'),
            // Vender como módulos (ModulosDeVenta).
            ...collect(array_keys(\App\Support\ModulosDeVenta::MODULOS))
                ->mapWithKeys(fn ($c) => [$c => $usuario->tienePermiso($c)])->all(),
            // Encargos: administrar el módulo. `lleva_encargos` viaja también
            // porque con esa sola —sin el permiso— la persona ya puede abrir
            // su propia ficha y ver de qué responde.
            'acceso_encargos'    => (bool) $usuario->acceso_encargos,
            'revisa_encargos'    => (bool) $usuario->revisa_encargos,
            'lleva_encargos'     => (bool) $usuario->lleva_encargos,
            've_todas_ordenes'   => (bool) $usuario->ve_todas_ordenes,
            'puede_fv2_sin_iva'  => (bool) $usuario->puede_fv2_sin_iva,
            // Si lleva algún paso del taller. Es lo único que decide si ve
            // "Mis pasos": ya no depende de qué rol tenga la persona.
            'tiene_pasos_produccion' => count($usuario->procesosQuePuedeTrabajar()) > 0,
            // Ver el taller: por permiso, o por llevar algún paso.
            've_produccion'      => $usuario->veProduccion(),
            // Las acciones de la tabla de permisos que tiene (App\Support\Permisos):
            // la app pregunta `auth.puede('produccion.manejar')` en vez de
            // repetir la regla. El servidor lo vuelve a mirar siempre.
            'permisos'           => \App\Support\Permisos::deLaSesion($usuario),
            // La tienda con la que trabaja HOY: la de su ficha o la que está
            // cubriendo (Usuario::tiendaDeTrabajo). La app la usa en todo el
            // día a día —Nueva orden, Inventario, Surtir, Traslado, Caja— sin
            // saber de reemplazos. La de la ficha va aparte.
            'tienda_default_id'  => $usuario->tiendaDeTrabajo(),
            'tienda_ficha_id'    => $usuario->tienda_default_id,
            'reemplazo'          => $this->reemplazoDeHoy($usuario),
            // Con qué cuentas alterna (hasta tres), en el orden en que las
            // agregó. Aquí viaja el QUIÉN; la sesión de los autorizados la
            // entrega aparte POST /auth/perfiles-alternos/sesiones.
            'perfiles_alternos'  => $this->listaDeAlternos($usuario),
            'firma_url'          => $usuario->firma_url,
            // La empresa con la que trabaja (Fase 5: SODEGE es el programa,
            // la empresa es Decasa u otra). La app pinta su nombre con esto.
            'empresa'            => \App\Support\EmpresaActual::paraLaApp($usuario->empresa_id ?? null),
            // Su barra de abajo, si la personalizó. Null = la de siempre.
            'nav_favoritos'      => $usuario->nav_favoritos,
            // Lo que puso en "Más" (puede ser [] = vacío). Null = lo de siempre.
            'nav_mas'            => $usuario->nav_mas,
            // Si quiere ver la plata del inventario (solo supervisores la ven).
            // Sin la columna, o sin escoger, se ve.
            'ver_valor_inventario' => $usuario->ver_valor_inventario === null ? true : (bool) $usuario->ver_valor_inventario,
            // Lo mismo en la Reserva de fábrica, con su propio interruptor.
            'ver_valor_reserva'    => $usuario->ver_valor_reserva === null ? true : (bool) $usuario->ver_valor_reserva,
        ];
    }

    /**
     * PATCH /api/auth/mi-inventario  { ver_valor?: bool, ver_valor_reserva?: bool }
     *
     * Los interruptores para ver o esconder cuánta plata hay: uno en
     * Inventario (`ver_valor`) y otro, aparte, en la Reserva de fábrica
     * (`ver_valor_reserva`) (usuario, 2026-11-17). Se guardan en la cuenta:
     * valen en el celular, en el computador y al recargar.
     *
     * El de Inventario es solo de supervisores (los demás nunca ven esa
     * plata). El de la Reserva esconde todo el resumen de arriba, no solo la
     * plata, y lo tiene cualquiera que entre a la Reserva (usuario,
     * 2026-12-18: "para todas las personas que se les active el módulo,
     * cualquier rol"). Es solo una preferencia de pantalla: no abre nada; la
     * plata la sigue mandando el resumen solo a supervisores.
     */
    public function guardarInventario(Request $request)
    {
        $u = $request->user();
        $data = $request->validate([
            'ver_valor'         => 'required_without:ver_valor_reserva|boolean',
            'ver_valor_reserva' => 'nullable|boolean',
        ]);
        if (array_key_exists('ver_valor', $data) && ! $u->puede('inventario.ver_valor')) {
            return response()->json(['message' => 'Solo los supervisores ven el valor del inventario.'], 403);
        }

        $cambios = [];
        if (array_key_exists('ver_valor', $data) && \App\Support\Esquema::columna('usuarios', 'ver_valor_inventario')) {
            $cambios['ver_valor_inventario'] = (bool) $data['ver_valor'];
        }
        if (array_key_exists('ver_valor_reserva', $data) && $data['ver_valor_reserva'] !== null
            && \App\Support\Esquema::columna('usuarios', 'ver_valor_reserva')) {
            $cambios['ver_valor_reserva'] = (bool) $data['ver_valor_reserva'];
        }
        if ($cambios) $u->update($cambios);
        $u->refresh();

        return response()->json([
            'ver_valor_inventario' => $u->ver_valor_inventario === null ? true : (bool) $u->ver_valor_inventario,
            'ver_valor_reserva'    => $u->ver_valor_reserva === null ? true : (bool) $u->ver_valor_reserva,
        ]);
    }

    /**
     * PATCH /api/auth/mi-nav
     * Qué módulos van en la barra de abajo, en ese orden. Se guarda en la
     * cuenta para que sea la misma en todos los aparatos. Mandar null vuelve
     * a la barra de siempre. Qué puede ver cada quien lo siguen decidiendo
     * los permisos: aquí solo se guarda el orden preferido, y la pantalla
     * descarta lo que ya no le corresponda.
     */
    public function guardarNav(Request $request)
    {
        $data = $request->validate([
            'nav_favoritos'   => 'nullable|array|max:4',
            'nav_favoritos.*' => 'string|max:40|regex:/^[a-z0-9\-_]+$/',
            // Lo que va en "Más" (2026-11-17). Puede ir vacío: Más sin nada.
            // Null = lo de siempre. Sin la llave (una app vieja) no se toca.
            'nav_mas'         => 'nullable|array|max:40',
            'nav_mas.*'       => 'string|max:40|regex:/^[a-z0-9\-_]+$/',
        ]);

        $lista = isset($data['nav_favoritos']) ? array_values(array_unique($data['nav_favoritos'])) : null;
        $cambios = ['nav_favoritos' => $lista ?: null];

        $mas = null;
        if ($request->exists('nav_mas') && \App\Support\Esquema::columna('usuarios', 'nav_mas')) {
            // Lo que ya va en la barra no se repite en "Más".
            $mas = isset($data['nav_mas'])
                ? array_values(array_diff(array_unique($data['nav_mas']), $lista ?? []))
                : null;
            $cambios['nav_mas'] = $mas;
        }
        $request->user()->update($cambios);

        return response()->json(['nav_favoritos' => $lista ?: null, 'nav_mas' => $request->user()->nav_mas]);
    }

    public function logout(Request $request)
    {
        $sesion = $request->user()->currentAccessToken();
        $sesion instanceof PersonalAccessToken ? SesionesAbiertas::cerrar($sesion) : $sesion->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function me(Request $request)
    {
        $usuario = $request->user()->load(['tiendaDefault:id,nombre,ciudad', 'rolAsignado', 'perfilesAlternos:id,nombre,email']);

        // Lo mismo que se manda al entrar, más lo que sólo hace falta cuando ya
        // se está adentro: con qué correo y en qué tienda.
        return response()->json(array_merge($this->datosDeSesion($usuario), [
            'email'          => $usuario->email,
            'tienda_default' => $usuario->tiendaDefault,
            // Para el aparato que ya estaba adentro antes de que existiera el pase.
            'pase'           => PaseDeAparato::crear($usuario),
        ]));
    }

    /**
     * PATCH /api/auth/mis-perfiles-alternos
     * Deja anotada la lista completa de cuentas con las que alterna, en ese
     * orden, para que el ajuste no se quede en este aparato. Mandar la lista
     * vacía las quita todas. Antes era una sola (`mi-perfil-alterno`).
     */
    public function guardarPerfilesAlternos(Request $request)
    {
        $max = Usuario::MAX_PERFILES - 1;
        $data = $request->validate([
            'usuario_ids'   => "present|array|max:$max",
            'usuario_ids.*' => 'integer|distinct|exists:usuarios,id',
        ]);

        $yo  = $request->user();
        $ids = array_values(array_unique(array_map('intval', $data['usuario_ids'])));
        if (in_array((int) $yo->id, $ids, true)) {
            return response()->json(['message' => 'No puedes alternar contigo mismo.'], 422);
        }

        // Se reescribe entera con la posición de cada uno: es la única forma
        // de que "quitar al segundo" deje al tercero donde iba.
        // Solo se manda la posición: a los que siguen en la lista se les
        // conserva la autorización (sync no toca las demás columnas). Anotar a
        // alguien aquí NO lo autoriza; eso lo hace él con su sesión (confirmar).
        $yo->perfilesAlternos()->sync(
            collect($ids)->mapWithKeys(fn ($id, $i) => [$id => ['posicion' => $i]])->all()
        );

        return response()->json([
            'ok'                => true,
            'usuario_ids'       => $ids,
            'perfiles_alternos' => $this->listaDeAlternos($yo->load('perfilesAlternos:id,nombre,email')),
        ]);
    }

    /**
     * POST /api/auth/perfiles-alternos/confirmar  (con la sesión del ALTERNO)
     *
     * La otra persona deja dicho que acepta turnarse la sesión con la cuenta
     * principal. Va con SU token —lo tiene quien acaba de escribir su
     * contraseña en ese aparato—, nunca con el de la principal: así nadie
     * queda autorizado sin haber puesto su propia contraseña.
     *
     * Solo autoriza un vínculo que la principal ya anotó (PATCH
     * mis-perfiles-alternos): hacen falta las dos partes de acuerdo.
     */
    public function confirmarPerfilAlterno(Request $request)
    {
        $data = $request->validate(['principal_id' => 'required|integer']);
        $yo   = $request->user();

        $tocadas = DB::table('perfiles_alternos')
            ->where('usuario_id', $data['principal_id'])
            ->where('alterno_id', $yo->id)
            ->update(['autorizado_at' => now(), 'updated_at' => now()]);

        if (! $tocadas) {
            return response()->json(['message' => 'Esa cuenta no te tiene entre sus perfiles.'], 404);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/auth/perfiles-alternos/sesiones  (con la sesión de la PRINCIPAL)
     *
     * Abre la sesión de los perfiles alternos que ya autorizaron, para que al
     * entrar desde otro celular —o después de que el navegador borró sus
     * datos— queden listos sin volver a escribir contraseñas. `tengo` son los
     * que el aparato ya tiene: a esos no se les crea otro token.
     *
     * `abiertas` dice además cuál es la sesión de cada uno. Desde que las
     * sesiones se cierran por falta de uso hacía falta: la del compañero que
     * lleva días sin entrar se vencía con la principal en uso, y al pasar a él
     * la app botaba a todos. A quien autorizó se le mantiene al día (o se le
     * abre otra si ya venció); de quien no, se contesta en `vencidas` para que
     * la app le pida la contraseña.
     *
     * Pasan los mismos candados que al entrar: a quien desactivaron o ya no
     * usa el programa no se le abre sesión.
     */
    public function sesionesDePerfilesAlternos(Request $request)
    {
        $data = $request->validate([
            'tengo'   => 'sometimes|array|max:' . Usuario::MAX_PERFILES,
            'tengo.*' => 'integer',
            'abiertas'              => 'sometimes|array|max:' . Usuario::MAX_PERFILES,
            'abiertas.*.usuario_id' => 'required|integer',
            'abiertas.*.sesion_id'  => 'required|integer',
        ]);
        $tengo = array_map('intval', $data['tengo'] ?? []);

        $yo = $request->user()->load('perfilesAlternos:id,nombre,email');

        $conCodigo = $this->pidenSuCodigo($yo);
        [$vencidas, $porAbrir] = $this->revisarAbiertas($yo, $data['abiertas'] ?? [], $conCodigo);
        $tengo = array_diff($tengo, $porAbrir);

        $faltan = $yo->perfilesAlternos
            ->filter(fn ($a) => $a->pivot->autorizado_at && ! in_array((int) $a->id, $tengo, true) && ! in_array((int) $a->id, $conCodigo, true))
            ->pluck('id');

        $sesiones = $faltan->isEmpty() ? collect() : $this->quienesPuedenEntrar()
            ->whereIn('id', $faltan)
            ->with(['rolAsignado', 'perfilesAlternos:id,nombre,email'])
            ->get()
            ->sortBy(fn ($u) => $faltan->search($u->id))
            ->map(fn ($u) => array_merge($this->sesionIniciada($u, $yo->nombre), ['email' => $u->email]))
            ->values();

        return response()->json([
            'perfiles_alternos' => $this->listaDeAlternos($yo),
            'sesiones'          => $sesiones,
            'vencidas'          => $vencidas,
        ]);
    }

    /**
     * Los perfiles que entran con código y no se abren solos desde esta cuenta:
     * si ella no lo tiene, su contraseña sola terminaría abriendo la del
     * supervisor. Se les pide entrar (la app los deja en "por activar").
     *
     * @return int[]
     */
    private function pidenSuCodigo(Usuario $yo): array
    {
        if (! SegundoPaso::prendido() || SegundoPaso::activo($yo) || $yo->perfilesAlternos->isEmpty()) return [];

        return Usuario::whereIn('id', $yo->perfilesAlternos->pluck('id'))->whereNotNull('dos_pasos_desde')
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Las sesiones de los demás perfiles que el aparato dice tener.
     *
     * @return array{0: int[], 1: int[]} [vencidas que piden contraseña, vencidas que se abren solas]
     */
    private function revisarAbiertas(Usuario $yo, array $abiertas, array $conCodigo = []): array
    {
        if (! $abiertas) return [[], []];

        $autorizados = $yo->perfilesAlternos->filter(fn ($a) => $a->pivot->autorizado_at)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $tokens = \App\Models\PersonalAccessToken::with('tokenable')->whereIn('id', array_column($abiertas, 'sesion_id'))->get()->keyBy('id');

        $vencidas = $porAbrir = $alDia = [];
        foreach ($abiertas as $a) {
            $id = (int) $a['usuario_id'];
            $s  = $tokens->get((int) $a['sesion_id']);
            $sirve = $s && $s->tokenable instanceof Usuario && (int) $s->tokenable->id === $id
                && $s->tokenable->activo && ! $s->tokenable->no_usa_programa
                && SesionesAbiertas::vigente($s, $s->tokenable);
            $autorizado = in_array($id, $autorizados, true);

            if ($sirve) {
                if ($autorizado && ($s->last_used_at === null || $s->last_used_at->lt(now()->subHours(12)))) $alDia[] = $s->id;
            } elseif ($autorizado && ! in_array($id, $conCodigo, true)) {
                $porAbrir[] = $id;
            } else {
                $vencidas[] = $id;
            }
        }
        if ($alDia) {
            DB::table('personal_access_tokens')->whereIn('id', $alDia)->update(['last_used_at' => now()]);
        }

        return [$vencidas, $porAbrir];
    }

    /** Con quiénes alterna, en orden, y si cada uno ya autorizó. */
    /**
     * Si hoy trabaja en otra tienda (reemplazo o apoyo), lo que la app dice en
     * su franja de arriba: "Estás cubriendo a Paola en Norte hasta el 30/12".
     * Un traslado no: es su tienda nueva, no algo de unos días.
     */
    private function reemplazoDeHoy(Usuario $usuario): ?array
    {
        $r = $usuario->movimientoDeHoy();
        if (! $r || $r->tipo === \App\Models\TiendaReemplazo::TRASLADO) return null;

        $r->loadMissing('tienda:id,nombre', 'reemplazaA:id,nombre');

        return [
            'id'            => $r->id,
            'tipo'          => $r->tipo,
            'tienda_id'     => (int) $r->tienda_id,
            'tienda_nombre' => $r->tienda?->nombre,
            'reemplaza_a'   => $r->reemplazaA?->nombre,
            'hasta'         => $r->hasta?->toDateString(),
        ];
    }

    private function listaDeAlternos(Usuario $usuario): array
    {
        return $usuario->perfilesAlternos
            ->map(fn ($a) => [
                'id'         => $a->id,
                'nombre'     => $a->nombre,
                'email'      => $a->email,
                'autorizado' => (bool) $a->pivot->autorizado_at,
            ])
            ->values()->all();
    }

    public function guardarFirma(Request $request)
    {
        $data = $request->validate(['firma_url' => ['required', 'string', 'max:500', 'url', 'regex:/^https:\/\//i']]);
        $request->user()->update(['firma_url' => $data['firma_url']]);
        return response()->json(['firma_url' => $data['firma_url']]);
    }

    /**
     * POST /api/auth/confirmar-clave — vuelve a escribir la contraseña para algo
     * grave (roles, pagar nómina, correos). Vale unos minutos en esta sesión.
     */
    public function confirmarClave(Request $request)
    {
        $data = $request->validate(['password' => 'required|string|max:200'], ['password.required' => 'Escribe tu contraseña.']);
        $yo   = $request->user();

        // La misma cuenta de fallos de Configuración: no son dos sitios para adivinar.
        FrenoDeEntrada::exigir('mi-cuenta:' . $yo->id, $yo, 'password', 'La contraseña no es correcta.',
            fn () => Hash::check($data['password'], (string) $yo->password));
        ClaveReciente::anotar($request);

        return response()->json(['minutos' => ClaveReciente::MINUTOS]);
    }

    public function actualizarCuenta(Request $request)
    {
        $usuario = $request->user();

        $data = $request->validate([
            'password_actual'          => 'required|string',
            'email'                    => 'nullable|email|max:200|unique:usuarios,email,' . $usuario->id,
            'password_nuevo'           => 'nullable|string|min:8|confirmed',
            'password_nuevo_confirmation' => 'nullable|string',
        ]);

        // El mismo freno de la entrada: con un celular ajeno abierto en la mano
        // se podía probar aquí la contraseña sin límite.
        $llave = 'mi-cuenta:' . $usuario->id;
        $freno = FrenoDeEntrada::apartar($llave, $this->huella($usuario));
        if ($freno['espera'] > 0) {
            return $this->queEspere($freno['espera'], 'Demasiados intentos con la contraseña actual.');
        }
        if (! Hash::check($data['password_actual'], $usuario->password)) {
            if ($freno['fallos'] === FrenoDeEntrada::INTENTOS) AvisarIntentosDeEntrada::dispatch($usuario->id);
            return response()->json([
                'message' => 'La contraseña actual no es correcta.' . FrenoDeEntrada::loQueSigue($freno['fallos']),
                'errors'  => ['password_actual' => ['Contraseña incorrecta.']],
            ], 422);
        }
        FrenoDeEntrada::soltar($llave);

        $updates = [];
        $correoNuevo = ! empty($data['email'])
            && mb_strtolower(trim($data['email'])) !== mb_strtolower(trim((string) $usuario->email));
        if (! empty($data['email'])) {
            $updates['email'] = $data['email'];
        }
        if (! empty($data['password_nuevo'])) {
            $updates['password'] = Hash::make($data['password_nuevo']);
        }

        if (empty($updates)) {
            return response()->json(['message' => 'No ingresaste ningún cambio.'], 422);
        }

        $usuario->update($updates);

        // Cambiar la contraseña o el correo cierra las sesiones de los demás
        // aparatos (esta sigue) y retira el permiso que había dado para que
        // otras cuentas le abrieran la sesión solas: si alguien la cambia es
        // porque ya no quiere que entren por ella. Vuelve a autorizar
        // escribiéndola.
        if (isset($updates['password']) || $correoNuevo) {
            $usuario->cortarAccesos($usuario->currentAccessToken(), $correoNuevo);
        }

        return response()->json([
            'message' => 'Cuenta actualizada correctamente.',
            'email'   => $usuario->email,
        ]);
    }
}
