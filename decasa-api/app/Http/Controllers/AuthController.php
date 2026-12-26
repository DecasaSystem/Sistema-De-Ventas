<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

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
        return Usuario::query()
            ->whereNotNull('email')
            ->whereNotNull('password')
            ->where('no_usa_programa', false)
            ->where('activo', true);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $usuario = $this->usuarioQuePuedeEntrar($request->email);

        if (! $usuario || ! Hash::check($request->password, $usuario->password)) {
            throw ValidationException::withMessages([
                'email' => ['Las credenciales no son correctas.'],
            ]);
        }

        return response()->json($this->sesionIniciada($usuario));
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

        $clientId = config('services.google.client_id');
        if (! $clientId) {
            return response()->json([
                'message' => 'Entrar con Google no está configurado en este servidor.',
            ], 503);
        }

        $datos = $this->verificarTokenGoogle($request->input('credential'), $clientId);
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

        return response()->json($this->sesionIniciada($usuario));
    }

    /**
     * Comprueba el ID token con Google y devuelve de quién es.
     *
     * Se le pregunta a Google en vez de validar la firma aquí para no sumar
     * una dependencia entera por un puñado de entradas al día: Google revisa
     * firma y vencimiento, y de este lado queda comprobar que el token sea
     * para ESTA aplicación y que el correo esté verificado. Sin lo primero,
     * cualquiera podría entrar con un token sacado de otra app.
     */
    private function verificarTokenGoogle(string $credential, string $clientId): ?array
    {
        try {
            $res = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $credential,
            ]);
        } catch (\Throwable) {
            return null;
        }

        if (! $res->successful()) {
            return null;
        }

        $datos = $res->json();
        $verificado = $datos['email_verified'] ?? false;

        if (($datos['aud'] ?? null) !== $clientId
            || empty($datos['email'])
            || empty($datos['sub'])
            || ! in_array($verificado, [true, 'true'], true)) {
            return null;
        }

        return ['email' => $datos['email'], 'sub' => $datos['sub']];
    }

    /** Sesión nueva: el token del aparato más quién es y qué puede hacer. */
    private function sesionIniciada(Usuario $usuario): array
    {
        return array_merge(
            ['token' => $usuario->createToken('decasa-token')->plainTextToken],
            $this->datosDeSesion($usuario)
        );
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
        $request->user()->currentAccessToken()->delete();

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
     * Pasan los mismos candados que al entrar: a quien desactivaron o ya no
     * usa el programa no se le abre sesión.
     */
    public function sesionesDePerfilesAlternos(Request $request)
    {
        $data = $request->validate([
            'tengo'   => 'sometimes|array|max:' . Usuario::MAX_PERFILES,
            'tengo.*' => 'integer',
        ]);
        $tengo = array_map('intval', $data['tengo'] ?? []);

        $yo = $request->user()->load('perfilesAlternos:id,nombre,email');

        $faltan = $yo->perfilesAlternos
            ->filter(fn ($a) => $a->pivot->autorizado_at && ! in_array((int) $a->id, $tengo, true))
            ->pluck('id');

        $sesiones = $faltan->isEmpty() ? collect() : $this->quienesPuedenEntrar()
            ->whereIn('id', $faltan)
            ->with(['rolAsignado', 'perfilesAlternos:id,nombre,email'])
            ->get()
            ->sortBy(fn ($u) => $faltan->search($u->id))
            ->map(fn ($u) => array_merge($this->sesionIniciada($u), ['email' => $u->email]))
            ->values();

        return response()->json([
            'perfiles_alternos' => $this->listaDeAlternos($yo),
            'sesiones'          => $sesiones,
        ]);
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

    public function actualizarCuenta(Request $request)
    {
        $usuario = $request->user();

        $data = $request->validate([
            'password_actual'          => 'required|string',
            'email'                    => 'nullable|email|max:200|unique:usuarios,email,' . $usuario->id,
            'password_nuevo'           => 'nullable|string|min:8|confirmed',
            'password_nuevo_confirmation' => 'nullable|string',
        ]);

        if (! Hash::check($data['password_actual'], $usuario->password)) {
            return response()->json([
                'message' => 'La contraseña actual no es correcta.',
                'errors'  => ['password_actual' => ['Contraseña incorrecta.']],
            ], 422);
        }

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
