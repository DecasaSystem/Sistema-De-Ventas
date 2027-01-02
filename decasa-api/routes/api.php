<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CitaController;
use App\Http\Controllers\VisitaController;
use App\Http\Controllers\RedesController;
use App\Http\Controllers\AgentePedidosController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\ClienteRedController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\OrdenController;
use App\Http\Controllers\OrdenMensajeController;
use App\Http\Controllers\OrdenFijadaController;
use App\Http\Controllers\PagoController;
use App\Http\Controllers\SolicitudCambioController;
use App\Http\Controllers\PersonalizacionController;
use App\Http\Controllers\ModuloItemController;
use App\Http\Controllers\ProduccionController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\PromocionController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\EncargoController;
use App\Http\Controllers\DevolucionController;
use App\Http\Controllers\GarantiaController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\RolController;
use App\Http\Controllers\TiendaController;
use App\Http\Controllers\TipoProcesoController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\DespachoController;
use App\Http\Controllers\SurtidoController;
use App\Http\Controllers\TrasladoController;
use App\Http\Controllers\VarianteController;
use App\Http\Controllers\FichaTecnicaController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\CamionController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\ConsultaCostoController;
use App\Http\Controllers\CotizacionController;
use App\Http\Controllers\PrecioItemController;
use App\Http\Controllers\ConfiguracionCostosController;
use App\Http\Controllers\PrecisionCotizadorController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReservaController;
use App\Http\Controllers\RestauracionController;
use App\Http\Controllers\CatalogoTelaController;
use App\Http\Controllers\InventarioTelaController;
use App\Http\Controllers\ConsumoTelaController;
use App\Http\Controllers\TipoVarianteController;
use App\Http\Controllers\ProductoVarianteConfigController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\CatalogoPublicoController;
use App\Http\Controllers\CatalogoVisualController;
use App\Http\Controllers\ComisionController;
use App\Http\Controllers\ReglaComisionController;
use App\Http\Controllers\EmpleadoController;
use App\Http\Controllers\NominaPagoController;
use App\Http\Controllers\NominaAjusteController;
use App\Http\Controllers\NominaBonificacionController;
use App\Http\Controllers\NominaPrestamoController;
use App\Http\Controllers\NominaProduccionController;
use App\Http\Controllers\NominaSueldoController;
use App\Http\Controllers\NominaConceptoEmpleadorController;
use App\Http\Controllers\NominaPrestacionController;
use App\Http\Controllers\FinanzasController;
use App\Http\Controllers\GastoController;
use App\Http\Controllers\GastoRecurrenteController;
use App\Http\Controllers\CategoriaGastoController;
use App\Http\Controllers\CuentaPorPagarController;
use App\Http\Controllers\NominaAusenciaController;
use Illuminate\Support\Facades\Route;

// ── Auth (público) ────────────────────────────────────────────────────────────
Route::post('/auth/login',  [AuthController::class, 'login'])->middleware('throttle:entrar');
Route::post('/auth/google', [AuthController::class, 'loginGoogle'])->middleware('throttle:entrar');
// El código de la app, después de acertar la contraseña o entrar con Google.
Route::post('/auth/segundo-paso', [AuthController::class, 'segundoPaso'])->middleware('throttle:entrar');
// La invitación que le llegó por correo (App\Services\InvitarCuenta): la llave es el enlace.
Route::get('/auth/invitaciones/{llave}',  [AuthController::class, 'verInvitacion'])->middleware('throttle:60,1');
Route::post('/auth/invitaciones/{llave}', [AuthController::class, 'aceptarInvitacion'])->middleware('throttle:entrar');
// Olvidé mi contraseña: el enlace llega al correo y sirve una vez (App\Services\RecuperarClave).
Route::post('/auth/olvide-clave',    [AuthController::class, 'olvideClave'])->middleware('throttle:recuperar');
Route::post('/auth/nueva-clave/ver', [AuthController::class, 'verNuevaClave'])->middleware('throttle:recuperar');
Route::post('/auth/nueva-clave',     [AuthController::class, 'nuevaClave'])->middleware('throttle:recuperar');

// ── Agentes de WhatsApp e Instagram (sin usuario, con token: TokenDelAgente) ──
// Ver docs/contrato-agentes.md.
Route::post('/redes/webhook', [RedesController::class, 'webhook'])->middleware(['agente', 'throttle:60,1']);
// Estado de los pedidos de un cliente, por su número de WhatsApp. Solo lectura y
// solo lo que el cliente puede saber de lo suyo (ver AgentePedidosController).
Route::get('/agentes/pedidos', [AgentePedidosController::class, 'index'])->middleware(['agente', 'throttle:60,1']);
// El cliente le dio a Elena su nombre o celular (o ella aprendió qué busca): se guarda en
// Clientes → Redes sin crear tarjeta. Solo escribe; no devuelve datos del cliente.
Route::post('/agentes/clientes-redes', [ClienteRedController::class, 'desdeAgente'])->middleware(['agente', 'throttle:120,1']);

// ── Catálogo público ─────────────────────────────────────────────────────────
// El link que se le manda a un cliente por WhatsApp. Sin contraseña, porque el
// cliente no tiene cuenta; con tope de peticiones, porque está abierto a
// internet. Solo lectura y solo de una sección.
Route::get('/catalogo/{seccion}', [CatalogoPublicoController::class, 'seccion'])
    ->middleware('throttle:60,1');

// Catálogos visuales: el material de diseño maquetado hoja por hoja. La
// portada lista las categorías; cada slug es un catálogo. También público.
// La política de privacidad: la enlazan la entrada y la pantalla de Google.
Route::get('/public/privacidad', \App\Http\Controllers\PrivacidadController::class)->middleware('throttle:60,1');

// Anexo de garantías: la página donde el cliente lo lee y firma, sin sesión.
// La llave es el token del enlace.
Route::get('/public/anexos/{token}', [\App\Http\Controllers\AnexoGarantiaController::class, 'publico'])
    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:60,1');
Route::post('/public/anexos/{token}/firmar', [\App\Http\Controllers\AnexoGarantiaController::class, 'firmar'])
    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:10,1');
// El cliente le pide un cambio al asesor en vez de firmar (declaración de
// diseños especiales) y descarga lo que firmó (anexo | declaracion).
Route::post('/public/anexos/{token}/cambio', [\App\Http\Controllers\AnexoGarantiaController::class, 'pedirCambio'])
    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:6,1');
Route::get('/public/anexos/{token}/pdf/{doc}', [\App\Http\Controllers\AnexoGarantiaController::class, 'pdfPublico'])
    ->where('token', '[A-Za-z0-9]{20,64}')->where('doc', 'anexo|declaracion')->middleware('throttle:10,1');

Route::get('/c', [CatalogoPublicoController::class, 'visuales'])->middleware('throttle:60,1');
Route::get('/c/{slug}', [CatalogoPublicoController::class, 'visual'])->middleware('throttle:60,1');

// ── VAPID public key (público — necesario antes de login para suscribir) ─────
Route::get('/push/vapid-key', [PushSubscriptionController::class, 'vapidKey']);

// ── Errores de la app (público: también lo que falla antes de entrar o al caerse
// la sesión). Solo escribe en el log ("[front]" en Render). Ver ErrorFrontController.
Route::post('/errores-front', [\App\Http\Controllers\ErrorFrontController::class, 'store'])->middleware('throttle:60,1');

// ── Rutas protegidas ─────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'segundo.paso'])->group(function () {

    Route::post('/auth/logout',    [AuthController::class, 'logout']);

    // Push subscriptions
    Route::post('/push/subscribe',   [PushSubscriptionController::class, 'subscribe']);
    Route::delete('/push/subscribe', [PushSubscriptionController::class, 'unsubscribe']);
    Route::get('/auth/me',         [AuthController::class, 'me']);
    Route::patch('/auth/mi-firma',   [AuthController::class, 'guardarFirma']);
    Route::patch('/auth/mi-nav',     [AuthController::class, 'guardarNav']);
    Route::patch('/auth/mi-inventario', [AuthController::class, 'guardarInventario']);
    // Qué avisos le llegan a uno como urgentes (Perfil). Apagarlos es del supervisor.
    Route::get('/auth/mis-notificaciones', [\App\Http\Controllers\NotificacionesUsuarioController::class, 'mias']);
    Route::put('/auth/mis-notificaciones', [\App\Http\Controllers\NotificacionesUsuarioController::class, 'guardarMias']);
    // Con quiénes alterna (hasta tres). Se manda la lista completa, en orden.
    Route::patch('/auth/mis-perfiles-alternos', [AuthController::class, 'guardarPerfilesAlternos']);
    Route::post('/auth/perfiles-alternos/confirmar', [AuthController::class, 'confirmarPerfilAlterno']);
    Route::post('/auth/perfiles-alternos/sesiones',  [AuthController::class, 'sesionesDePerfilesAlternos']);
    Route::patch('/auth/mi-cuenta',  [AuthController::class, 'actualizarCuenta']);
    Route::get('/auth/mis-datos',    [\App\Http\Controllers\MisDatosController::class, 'show']);
    Route::patch('/auth/mis-datos',  [\App\Http\Controllers\MisDatosController::class, 'update'])->middleware('throttle:20,1');
    // Escribir otra vez la contraseña antes de algo grave (rutas con `clave`).
    Route::post('/auth/confirmar-clave', [AuthController::class, 'confirmarClave']);
    // Código para entrar (Configuración → Seguridad). Ver App\Services\SegundoPaso.
    Route::get('/auth/dos-pasos',            [\App\Http\Controllers\SegundoPasoController::class, 'index']);
    Route::post('/auth/dos-pasos/preparar',  [\App\Http\Controllers\SegundoPasoController::class, 'preparar']);
    Route::post('/auth/dos-pasos/activar',   [\App\Http\Controllers\SegundoPasoController::class, 'activar'])->middleware('throttle:20,1');
    Route::post('/auth/dos-pasos/respaldos', [\App\Http\Controllers\SegundoPasoController::class, 'respaldos']);
    Route::delete('/auth/dos-pasos/aparatos', [\App\Http\Controllers\SegundoPasoController::class, 'olvidarAparatos']);
    Route::delete('/auth/dos-pasos',         [\App\Http\Controllers\SegundoPasoController::class, 'quitarMio']);
    // Mis sesiones: cada quien ve y cierra las suyas.
    Route::get('/auth/sesiones',         [\App\Http\Controllers\SesionesController::class, 'index']);
    Route::delete('/auth/sesiones',      [\App\Http\Controllers\SesionesController::class, 'cerrarLasDemas']);
    Route::delete('/auth/sesiones/cuentas/{usuarioId}', [\App\Http\Controllers\SesionesController::class, 'quitarCuenta'])->whereNumber('usuarioId');
    Route::delete('/auth/sesiones/{id}', [\App\Http\Controllers\SesionesController::class, 'cerrar'])->whereNumber('id');

    // Tiendas (solo lectura — usada por el selector de tienda en la orden)
    Route::get('/tiendas', [TiendaController::class, 'index']);

    // Cómo se llama cada cosa en esta empresa. Leerlo lo necesita cualquiera
    // que entre —son los nombres de su propia pantalla—; cambiarlo, no.
    Route::get('/modulos',      [PersonalizacionController::class, 'modulos']);
    Route::get('/herramientas', [PersonalizacionController::class, 'herramientas']);
    // Los textos de Gestión → Documentos que la app usa con el cliente
    // (mensajes de WhatsApp, empresa, acta). Editarlos es de supervisor.
    Route::get('/textos-del-negocio', [\App\Http\Controllers\PlantillaDocumentoController::class, 'textosDelNegocio']);
    // Interruptores de Gestión → Ajustes (p. ej. si se califica al taller).
    // Leerlos, cualquiera; cambiarlos, supervisor.
    Route::get('/ajustes-sistema', [\App\Http\Controllers\AjustesSistemaController::class, 'index']);

    // Los ítems de un módulo creado a partir de Telas (Espumas, Hilos...).
    // Es la pantalla de Telas sobre otra tabla; el permiso se mira adentro,
    // igual que en /inventario-telas, y es el mismo de las telas.
    Route::prefix('/modulos/{clave}/items')->group(function () {
        Route::get('/',            [ModuloItemController::class, 'index']);
        Route::get('/proveedores', [ModuloItemController::class, 'proveedores']);
        Route::post('/',           [ModuloItemController::class, 'store']);
        Route::post('/recargar',   [ModuloItemController::class, 'recargar']);
        Route::post('/descontar',  [ModuloItemController::class, 'descontar']);
        Route::patch('/{id}',      [ModuloItemController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}',     [ModuloItemController::class, 'destroy'])->whereNumber('id');
    });

    // Qué días se abre (horario + días especiales + festivos): lo leen Nueva orden,
    // Citas, Visitas y Despacho para avisar antes de escoger un día cerrado.
    Route::get('/calendario', [\App\Http\Controllers\CalendarioController::class, 'index']);
    // Fecha prometida sugerida por lo que tarda el taller (PlantillasTaller).
    Route::get('/calendario/fecha-sugerida', [\App\Http\Controllers\CalendarioController::class, 'fechaSugerida']);
    // Capacidad del taller por paso (Fase 2 paso 5, 2026-12-22): ritmo real o ajustado en Gestión.
    Route::get('/taller/capacidad', [\App\Http\Controllers\CapacidadTallerController::class, 'index']);
    Route::put('/taller/capacidad', [\App\Http\Controllers\CapacidadTallerController::class, 'guardar']);

    // Bitácora de auditoría (auditoría ERP 2026-12-21): solo lectura, la regla de
    // quién la ve está en el controlador (super admin; supervisores si no hay ninguno).
    Route::get('/auditoria', [\App\Http\Controllers\AuditoriaController::class, 'index']);

    Route::middleware('role:supervisor')->group(function () {
        Route::patch('/modulos',            [PersonalizacionController::class, 'guardarModulos']);
        Route::post('/modulos',             [PersonalizacionController::class, 'crearModulo']);
        Route::delete('/modulos/{id}',      [PersonalizacionController::class, 'eliminarModulo'])->whereNumber('id');
        Route::post('/herramientas',        [PersonalizacionController::class, 'crearHerramienta']);
        Route::patch('/herramientas/{id}',  [PersonalizacionController::class, 'actualizarHerramienta'])->whereNumber('id');
        Route::delete('/herramientas/{id}', [PersonalizacionController::class, 'eliminarHerramienta'])->whereNumber('id');
        Route::patch('/ajustes-sistema',    [\App\Http\Controllers\AjustesSistemaController::class, 'update']);
        // Días que no se abre como siempre (24 y 31 dic, inventario): los leen
        // Herramientas y los agentes de chat. Ver SedesYHorario.
        Route::get('/dias-especiales',         [\App\Http\Controllers\DiaEspecialController::class, 'index']);
        Route::post('/dias-especiales',        [\App\Http\Controllers\DiaEspecialController::class, 'store']);
        Route::patch('/dias-especiales/{id}',  [\App\Http\Controllers\DiaEspecialController::class, 'update'])->whereNumber('id');
        Route::delete('/dias-especiales/{id}', [\App\Http\Controllers\DiaEspecialController::class, 'destroy'])->whereNumber('id');

        // Textos de documentos (Gestión → Documentos): anexo de garantías y
        // orden de entrega. Cada guardado es una versión nueva.
        Route::get('/plantillas-documento',         [\App\Http\Controllers\PlantillaDocumentoController::class, 'index']);
        Route::get('/plantillas-documento/{clave}', [\App\Http\Controllers\PlantillaDocumentoController::class, 'show'])->where('clave', '[a-z_]+');
        Route::put('/plantillas-documento/{clave}', [\App\Http\Controllers\PlantillaDocumentoController::class, 'update'])->where('clave', '[a-z_]+');

        // Catálogos visuales (Gestión → Catálogos)
        Route::get('/catalogos-visuales',                        [CatalogoVisualController::class, 'index']);
        Route::post('/catalogos-visuales',                       [CatalogoVisualController::class, 'store']);
        Route::get('/catalogos-visuales/{id}',                   [CatalogoVisualController::class, 'show'])->whereNumber('id');
        Route::patch('/catalogos-visuales/{id}',                 [CatalogoVisualController::class, 'update'])->whereNumber('id');
        Route::delete('/catalogos-visuales/{id}',                [CatalogoVisualController::class, 'destroy'])->whereNumber('id');
        Route::post('/catalogos-visuales/{id}/paginas',          [CatalogoVisualController::class, 'agregarPaginas'])->whereNumber('id');
        Route::patch('/catalogos-visuales/{id}/paginas/orden',   [CatalogoVisualController::class, 'reordenarPaginas'])->whereNumber('id');
        Route::patch('/catalogos-visuales/{id}/paginas/{pid}',   [CatalogoVisualController::class, 'actualizarPagina'])->whereNumber('id')->whereNumber('pid');
        Route::delete('/catalogos-visuales/{id}/paginas/{pid}',  [CatalogoVisualController::class, 'eliminarPagina'])->whereNumber('id')->whereNumber('pid');
    });

    // Gestión de tiendas (crear, editar, eliminar) — solo supervisor
    Route::middleware('role:supervisor')->group(function () {
        Route::get('/tiendas/admin',    [TiendaController::class, 'adminIndex']);
        Route::post('/tiendas',         [TiendaController::class, 'store']);
        Route::patch('/tiendas/{id}',   [TiendaController::class, 'update'])->whereNumber('id');
        Route::delete('/tiendas/{id}',  [TiendaController::class, 'destroy'])->whereNumber('id');
        // Asistente para cerrar una tienda: qué queda y a dónde pasa su gente.
        Route::get('/tiendas/{id}/cierre',  [TiendaController::class, 'cierre'])->whereNumber('id');
        Route::post('/tiendas/{id}/cerrar', [TiendaController::class, 'cerrar'])->whereNumber('id');
    });

    // Procesos del taller: los mantiene el supervisor desde Produccion.
    // Leer puede cualquiera —las listas necesitan nombres y colores—, escribir
    // lo valida el controlador.
    Route::get('/tipos-proceso',           [TipoProcesoController::class, 'index']);
    Route::post('/tipos-proceso',          [TipoProcesoController::class, 'store']);
    Route::patch('/tipos-proceso/ajustes', [TipoProcesoController::class, 'ajustes']);
    Route::patch('/tipos-proceso/grupos',  [TipoProcesoController::class, 'grupos']);
    Route::patch('/tipos-proceso/prefabricados', [TipoProcesoController::class, 'prefabricados']);
    Route::patch('/tipos-proceso/{id}',    [TipoProcesoController::class, 'update'])->whereNumber('id');
    Route::delete('/tipos-proceso/{id}',   [TipoProcesoController::class, 'destroy'])->whereNumber('id');

    // Roles/puestos de trabajo, configurables desde Gestión. Cambiarlos pide
    // otra vez la contraseña (`clave`), como pagar nómina: ver ClaveReciente.
    Route::get('/roles',           [RolController::class, 'index']);
    Route::post('/roles',          [RolController::class, 'store'])->middleware('clave');
    Route::patch('/roles/{id}',    [RolController::class, 'update'])->whereNumber('id')->middleware('clave');
    Route::delete('/roles/{id}',   [RolController::class, 'destroy'])->whereNumber('id')->middleware('clave');

    // Nómina — los ciclos de pago se calculan del calendario según la
    // frecuencia de cada trabajador; no hay períodos que crear a mano.
    // Todo bajo acceso_nomina.
    Route::middleware('permiso:acceso_nomina')->prefix('nomina')->group(function () {
        Route::get('/sueldos',              [NominaSueldoController::class, 'index']);
        Route::post('/sueldos',             [NominaSueldoController::class, 'store']);
        Route::patch('/sueldos/{id}',       [NominaSueldoController::class, 'update'])->whereNumber('id');
        Route::delete('/sueldos/{id}',      [NominaSueldoController::class, 'destroy'])->whereNumber('id');

        // Lo que la empresa paga por detrás de la nómina (aportes y
        // prestaciones): no se le paga al trabajador, lo lee Finanzas. Todo
        // configurable porque la ley cambia: conceptos, porcentaje con fecha.
        // Ojo con el orden: /ajustes y /tarifas/{id} antes de /{id}.
        Route::get('/conceptos-empleador',                 [NominaConceptoEmpleadorController::class, 'index']);
        Route::post('/conceptos-empleador',                [NominaConceptoEmpleadorController::class, 'store']);
        Route::put('/conceptos-empleador/ajustes',         [NominaConceptoEmpleadorController::class, 'guardarAjustes']);
        Route::delete('/conceptos-empleador/tarifas/{id}', [NominaConceptoEmpleadorController::class, 'quitarTarifa'])->whereNumber('id');
        Route::patch('/conceptos-empleador/{id}',          [NominaConceptoEmpleadorController::class, 'update'])->whereNumber('id');
        Route::post('/conceptos-empleador/{id}/tarifas',   [NominaConceptoEmpleadorController::class, 'agregarTarifa'])->whereNumber('id');

        // Prestaciones que se pagan (prima, cesantías, intereses, vacaciones) y
        // liquidaciones al retiro. Lo que se debe sale de lo provisionado en
        // cada pago. Literales antes de {id}.
        Route::get('/prestaciones',                    [NominaPrestacionController::class, 'index']);
        Route::get('/prestaciones/vacaciones',         [NominaPrestacionController::class, 'vacaciones']);
        Route::post('/prestaciones/vacaciones',        [NominaPrestacionController::class, 'registrarVacaciones'])->middleware('clave');
        Route::get('/prestaciones/vacaciones/fechas',  [NominaPrestacionController::class, 'fechasVacaciones']);
        Route::get('/prestaciones/historial',          [NominaPrestacionController::class, 'historial']);
        Route::get('/prestaciones/ajustes',            [NominaPrestacionController::class, 'ajustes']);
        Route::put('/prestaciones/ajustes',            [NominaPrestacionController::class, 'guardarAjustes']);
        Route::post('/prestaciones/pagar',             [NominaPrestacionController::class, 'pagar'])->middleware('clave');
        Route::post('/prestaciones/{id}/anular',       [NominaPrestacionController::class, 'anular'])->whereNumber('id');
        Route::get('/liquidaciones',                   [NominaPrestacionController::class, 'liquidaciones']);
        Route::post('/liquidaciones/calcular',         [NominaPrestacionController::class, 'calcular']);
        Route::post('/liquidaciones',                  [NominaPrestacionController::class, 'store'])->middleware('clave');
        Route::post('/liquidaciones/{id}/anular',      [NominaPrestacionController::class, 'anularLiquidacion'])->whereNumber('id');
        Route::get('/liquidaciones/{id}/pdf',          [NominaPrestacionController::class, 'pdf'])->whereNumber('id');

        // Los trabajadores NO se crean acá: se dan de alta una sola vez en
        // Trabajadores (/usuarios) y aparecen solos en esta lista. Desde acá
        // solo se les asigna lo de nómina (sueldo, bonificación, frecuencia).
        Route::get('/empleados',            [EmpleadoController::class, 'index']);
        // Ojo con el orden: /lote antes de /{id} o se lo traga como parametro.
        Route::patch('/empleados/lote',     [EmpleadoController::class, 'lote']);
        Route::patch('/empleados/{id}',     [EmpleadoController::class, 'update'])->whereNumber('id');
        Route::delete('/empleados/{id}',    [EmpleadoController::class, 'destroy'])->whereNumber('id');

        // Ojo con el orden: /pagos/pendientes tiene que ir antes de
        // cualquier /pagos/{id} para que no se lo trague como parámetro.
        Route::get('/pagos/pendientes',     [NominaPagoController::class, 'pendientes']);
        Route::post('/pagos/lote',          [NominaPagoController::class, 'lote'])->middleware('clave');
        Route::get('/pagos',                [NominaPagoController::class, 'index']);
        Route::post('/pagos',               [NominaPagoController::class, 'store'])->middleware('clave');
        Route::delete('/pagos/{id}',        [NominaPagoController::class, 'destroy'])->whereNumber('id');
        // Desprendible (colilla) de un pago y certificado laboral, en PDF.
        Route::get('/pagos/{id}/desprendible', [NominaPagoController::class, 'desprendible'])->whereNumber('id');
        Route::get('/empleados/{id}/certificado', [NominaPagoController::class, 'certificado'])->whereNumber('id');

        Route::get('/ausencias',            [NominaAusenciaController::class, 'index']);
        Route::post('/ausencias',           [NominaAusenciaController::class, 'store']);
        Route::delete('/ausencias/{id}',    [NominaAusenciaController::class, 'destroy'])->whereNumber('id');

        // Prestamos que se descuentan solos por cuotas.
        Route::get('/prestamos',            [NominaPrestamoController::class, 'index']);
        Route::post('/prestamos',           [NominaPrestamoController::class, 'store'])->middleware('clave');
        Route::patch('/prestamos/{id}',     [NominaPrestamoController::class, 'update'])->whereNumber('id');
        Route::delete('/prestamos/{id}',    [NominaPrestamoController::class, 'destroy'])->whereNumber('id');
        // Adelantos de sueldo: se entrega antes y el próximo pago lo descuenta.
        Route::get('/adelantos',            [\App\Http\Controllers\NominaAdelantoController::class, 'index']);
        Route::post('/adelantos',           [\App\Http\Controllers\NominaAdelantoController::class, 'store'])->middleware('clave');
        Route::delete('/adelantos/{id}',    [\App\Http\Controllers\NominaAdelantoController::class, 'destroy'])->whereNumber('id');
        // Lo que el trabajador paga por fuera de la nómina ("el 10 llega y paga todo").
        Route::post('/prestamos/{id}/abonos', [NominaPrestamoController::class, 'abonar'])->whereNumber('id');
        Route::delete('/prestamos/{id}/abonos/{abonoId}', [NominaPrestamoController::class, 'quitarAbono'])
            ->whereNumber('id')->whereNumber('abonoId');

        Route::get('/ajustes',              [NominaAjusteController::class, 'index']);
        Route::post('/ajustes',             [NominaAjusteController::class, 'store']);
        Route::delete('/ajustes/{id}',      [NominaAjusteController::class, 'destroy'])->whereNumber('id');

        // Horas extra y recargos, y sus tipos con el % por fechas.
        Route::get('/horas-extra/tipos',                [\App\Http\Controllers\NominaHoraExtraController::class, 'tipos']);
        Route::post('/horas-extra/tipos',               [\App\Http\Controllers\NominaHoraExtraController::class, 'crearTipo']);
        Route::patch('/horas-extra/tipos/{id}',         [\App\Http\Controllers\NominaHoraExtraController::class, 'editarTipo'])->whereNumber('id');
        Route::post('/horas-extra/tipos/{id}/tarifas',  [\App\Http\Controllers\NominaHoraExtraController::class, 'agregarTarifa'])->whereNumber('id');
        Route::delete('/horas-extra/tarifas/{id}',      [\App\Http\Controllers\NominaHoraExtraController::class, 'quitarTarifa'])->whereNumber('id');
        Route::get('/horas-extra',                      [\App\Http\Controllers\NominaHoraExtraController::class, 'index']);
        Route::post('/horas-extra',                     [\App\Http\Controllers\NominaHoraExtraController::class, 'store']);
        Route::patch('/horas-extra/{id}',               [\App\Http\Controllers\NominaHoraExtraController::class, 'update'])->whereNumber('id');
        Route::delete('/horas-extra/{id}',              [\App\Http\Controllers\NominaHoraExtraController::class, 'destroy'])->whereNumber('id');

        // Lo que el trabajador produjo, que es lo que suma para el bono.
        Route::get('/producciones',         [NominaProduccionController::class, 'index']);
        Route::post('/producciones',        [NominaProduccionController::class, 'store']);
        Route::delete('/producciones/{id}', [NominaProduccionController::class, 'destroy'])->whereNumber('id');

        // Trabajo del taller: lo que hizo cada uno (de Producción), para su hoja.
        // Sección aparte: no suma a la bonificación ni a los pagos.
        Route::get('/trabajo-taller',     [\App\Http\Controllers\NominaTrabajoTallerController::class, 'index']);
        Route::get('/trabajo-taller/pdf', [\App\Http\Controllers\NominaTrabajoTallerController::class, 'pdf']);

        // Esquemas de bonificación y su escalera de metas.
        Route::get('/bonificaciones',              [NominaBonificacionController::class, 'index']);
        Route::post('/bonificaciones',             [NominaBonificacionController::class, 'store']);
        // El bono entero con su cuadro de escalones, de una vez.
        Route::post('/bonificaciones/cuadro',      [NominaBonificacionController::class, 'crearConCuadro']);
        Route::put('/bonificaciones/{id}/cuadro',  [NominaBonificacionController::class, 'guardarCuadro'])->whereNumber('id');
        Route::patch('/bonificaciones/{id}',       [NominaBonificacionController::class, 'update'])->whereNumber('id');
        Route::delete('/bonificaciones/{id}',      [NominaBonificacionController::class, 'destroy'])->whereNumber('id');
        Route::post('/bonificaciones/{id}/metas',  [NominaBonificacionController::class, 'agregarMeta'])->whereNumber('id');
        Route::patch('/metas/{id}',                [NominaBonificacionController::class, 'actualizarMeta'])->whereNumber('id');
        Route::delete('/metas/{id}',               [NominaBonificacionController::class, 'eliminarMeta'])->whereNumber('id');
    });

    // Proveedores: cualquiera lee; crear/editar necesita acceso_proveedores
    // (predeterminado para supervisor, activable para el resto); borrar sigue
    // siendo solo del supervisor.
    Route::get('/proveedores',           [ProveedorController::class, 'index']);
    Route::middleware('permiso:acceso_proveedores,supervisor')->group(function () {
        Route::post('/proveedores',          [ProveedorController::class, 'store']);
        Route::patch('/proveedores/{id}',    [ProveedorController::class, 'update'])->whereNumber('id');
    });
    Route::delete('/proveedores/{id}',   [ProveedorController::class, 'destroy'])->whereNumber('id')->middleware('role:supervisor');

    // Compras: la lista de "hay que comprar tal cosa". A diferencia de
    // Proveedores, acá NO hay excepción automática para supervisor: es una
    // bandera activable persona por persona, para cualquier rol, como
    // acceso_surtir — el supervisor también necesita acceso_compras prendido.
    // Borrar (solo pendientes) además exige ser supervisor.
    Route::middleware('permiso:acceso_compras')->group(function () {
        Route::get('/compras',                 [CompraController::class, 'index']);
        Route::post('/compras',                [CompraController::class, 'store']);
        Route::patch('/compras/{id}/comprar',  [CompraController::class, 'marcarComprado'])->whereNumber('id');
        Route::delete('/compras/{id}',         [CompraController::class, 'destroy'])->whereNumber('id')->middleware('role:supervisor');

        // Ciclo de compras (auditoría ERP, Fase 2; 2026-12-22): orden de compra → recepción → factura.
        // Rutas literales antes de las de {id}.
        Route::get('/compras/ajustes',                    [\App\Http\Controllers\OrdenCompraController::class, 'ajustes']);
        Route::put('/compras/ajustes',                    [\App\Http\Controllers\OrdenCompraController::class, 'guardarAjustes']);
        Route::get('/compras/materiales',                 [\App\Http\Controllers\OrdenCompraController::class, 'materiales']);
        // Lo sugerido para comprar (Fase 2 paso 4, 2026-12-22).
        Route::get('/compras/sugerido',                   [\App\Http\Controllers\ReabastecimientoController::class, 'materiales']);
        Route::get('/compras/materiales/{id}/precios',    [\App\Http\Controllers\OrdenCompraController::class, 'precios'])->whereNumber('id');
        Route::get('/compras/proveedores/evaluacion',     [\App\Http\Controllers\OrdenCompraController::class, 'evaluacion']);
        Route::get('/compras/ordenes',                    [\App\Http\Controllers\OrdenCompraController::class, 'index']);
        Route::post('/compras/ordenes',                   [\App\Http\Controllers\OrdenCompraController::class, 'store']);
        Route::get('/compras/ordenes/{id}',               [\App\Http\Controllers\OrdenCompraController::class, 'show'])->whereNumber('id');
        foreach (['aprobar', 'rechazar', 'enviada', 'cerrar', 'anular', 'recibir'] as $accion) {
            Route::post("/compras/ordenes/{id}/{$accion}", [\App\Http\Controllers\OrdenCompraController::class, $accion])->whereNumber('id');
        }
        Route::post('/compras/ordenes/{id}/facturas',     [\App\Http\Controllers\OrdenCompraController::class, 'factura'])->whereNumber('id');
    });

    // Encargos: de qué responde cada trabajador (herramientas, equipos) y la
    // revista que se le pasa cada cierto tiempo.
    //
    // Tres niveles, de menos a más:
    //  · sin nada          → solo la ficha PROPIA (/encargos/mios), para saber
    //                        de qué responde uno mismo.
    //  · acceso_encargos   → mirar quién tiene qué. Solo lectura.
    //  · revisa_encargos   → entregar, pasar revista y descontar. Es quien
    //                        hace los checks, y a quien le llegan los avisos.
    // Sin excepción automática para supervisor (misma regla que Compras),
    // salvo para designar revisores: si no, con el módulo recién estrenado no
    // habría quién nombrara al primero.
    Route::get('/encargos/mios',                  [EncargoController::class, 'mios']);
    // Sin permiso solo pasa si el id es el suyo; lo valida el controlador.
    Route::get('/encargos/trabajadores/{id}',     [EncargoController::class, 'trabajador'])->whereNumber('id');
    Route::get('/encargos/revisiones/{id}',       [EncargoController::class, 'revision'])->whereNumber('id');

    Route::middleware('permiso:acceso_encargos')->group(function () {
        Route::get('/encargos/trabajadores',      [EncargoController::class, 'trabajadores']);
    });

    Route::put('/encargos/revisores', [EncargoController::class, 'guardarRevisores'])
        ->middleware('permiso:revisa_encargos,supervisor');

    Route::middleware('permiso:revisa_encargos')->group(function () {
        Route::put('/encargos/config',            [EncargoController::class, 'guardarConfig']);
        Route::post('/encargos/revisiones',       [EncargoController::class, 'guardarRevision']);
        Route::post('/encargos',                  [EncargoController::class, 'store']);
        Route::patch('/encargos/{id}',            [EncargoController::class, 'update'])->whereNumber('id');
        Route::post('/encargos/{id}/cerrar',      [EncargoController::class, 'cerrar'])->whereNumber('id');
        Route::delete('/encargos/{id}',           [EncargoController::class, 'destroy'])->whereNumber('id');
    });

    // Devoluciones: lo que volvió en el camión porque llegó dañado.
    // Leer la lista es abierto —el vendedor necesita saber en qué quedó la
    // orden de su cliente—; decidir qué se hace lo valida el controlador
    // contra gestiona_produccion, que es la supervisora del taller.
    Route::get('/devoluciones',                [DevolucionController::class, 'index']);
    // Lo que el cliente devolvió en un cambio de producto y falta recoger.
    Route::get('/devoluciones/por-recoger',    [DevolucionController::class, 'porRecoger']);
    Route::get('/devoluciones/destinos',       [DevolucionController::class, 'destinos']);
    Route::post('/devoluciones/{id}/recibir',  [DevolucionController::class, 'recibir'])->whereNumber('id');
    Route::patch('/devoluciones/{id}/recogida', [DevolucionController::class, 'reprogramar'])->whereNumber('id');
    Route::post('/devoluciones',               [DevolucionController::class, 'store']);
    Route::post('/devoluciones/{id}/decidir',  [DevolucionController::class, 'decidir'])->whereNumber('id');

    // Garantías: lo que se daña después de entregado. Reporta quien ve la
    // orden; decide quien gestiona el taller o un supervisor (el cambio por
    // otro producto, solo supervisor). Lo valida el controlador.
    Route::get('/garantias',                   [GarantiaController::class, 'index']);
    Route::get('/garantias/opciones',          [GarantiaController::class, 'opciones']);
    Route::get('/garantias/stock',             [GarantiaController::class, 'stock']);
    Route::post('/garantias',                  [GarantiaController::class, 'store']);
    Route::post('/garantias/{id}/decidir',     [GarantiaController::class, 'decidir'])->whereNumber('id');
    Route::post('/garantias/{id}/recibir',     [GarantiaController::class, 'recibir'])->whereNumber('id');
    Route::post('/garantias/{id}/visita',      [GarantiaController::class, 'visita'])->whereNumber('id');
    Route::post('/garantias/{id}/recibir-devolucion', [GarantiaController::class, 'recibirDevolucion'])->whereNumber('id');

    // Reserva / Fábrica
    // Prefabricados: piezas a medio hacer de la fábrica (esqueletos, asientos
    // sin tapizar). No se venden; los ven quienes ven Reserva o Producción
    // (lo revisa el controlador con Usuario::vePrefabricados). 2026-12-11.
    Route::get('/prefabricados',                          [\App\Http\Controllers\PrefabricadoController::class, 'index']);
    Route::get('/prefabricados/para-producto',            [\App\Http\Controllers\PrefabricadoController::class, 'paraProducto']);
    Route::get('/prefabricados/productos',                [\App\Http\Controllers\PrefabricadoController::class, 'productos']);
    // "Nuevo" crea el producto con lo que pide Inventario (2026-12-21).
    Route::post('/prefabricados/producto-nuevo',          [\App\Http\Controllers\PrefabricadoController::class, 'crearProducto']);
    Route::get('/prefabricados/productos/{productoId}/datos', [\App\Http\Controllers\PrefabricadoController::class, 'datosProducto'])->whereNumber('productoId');
    Route::patch('/prefabricados/productos/{productoId}/datos', [\App\Http\Controllers\PrefabricadoController::class, 'editarDatosProducto'])->whereNumber('productoId');
    Route::delete('/prefabricados/productos/{productoId}', [\App\Http\Controllers\PrefabricadoController::class, 'eliminarProducto'])->whereNumber('productoId');
    Route::post('/prefabricados/productos/{productoId}/stock', [\App\Http\Controllers\PrefabricadoController::class, 'stockProducto'])->whereNumber('productoId');
    Route::post('/prefabricados/productos/{productoId}/minimo', [\App\Http\Controllers\PrefabricadoController::class, 'minimoProducto'])->whereNumber('productoId');
    Route::post('/prefabricados/productos/{productoId}/terminar', [\App\Http\Controllers\PrefabricadoController::class, 'terminarProducto'])->whereNumber('productoId');
    Route::get('/prefabricados/productos/{productoId}/movimientos', [\App\Http\Controllers\PrefabricadoController::class, 'movimientosProducto'])->whereNumber('productoId');
    Route::post('/prefabricados/productos/{productoId}/pasar', [\App\Http\Controllers\PrefabricadoController::class, 'pasarProducto'])->whereNumber('productoId');
    Route::post('/prefabricados/{id}/pasar',              [\App\Http\Controllers\PrefabricadoController::class, 'pasarSuelto'])->whereNumber('id');
    Route::post('/prefabricados/productos/{productoId}/completar', [\App\Http\Controllers\PrefabricadoController::class, 'completarProducto'])->whereNumber('productoId');
    Route::post('/prefabricados/{id}/producto',           [\App\Http\Controllers\PrefabricadoController::class, 'asegurarProducto'])->whereNumber('id');
    Route::post('/prefabricados/{id}/terminar',           [\App\Http\Controllers\PrefabricadoController::class, 'terminarSuelto'])->whereNumber('id');
    Route::post('/prefabricados/{id}/editar',             [\App\Http\Controllers\PrefabricadoController::class, 'editarSuelto'])->whereNumber('id');
    Route::delete('/prefabricados/{id}',                  [\App\Http\Controllers\PrefabricadoController::class, 'eliminarSuelto'])->whereNumber('id');
    Route::post('/prefabricados',                         [\App\Http\Controllers\PrefabricadoController::class, 'store']);
    Route::patch('/prefabricados/{id}',                   [\App\Http\Controllers\PrefabricadoController::class, 'update'])->whereNumber('id');
    Route::patch('/prefabricados/{id}/activo',            [\App\Http\Controllers\PrefabricadoController::class, 'activo'])->whereNumber('id');
    Route::post('/prefabricados/{id}/movimiento',         [\App\Http\Controllers\PrefabricadoController::class, 'movimiento'])->whereNumber('id');
    Route::get('/prefabricados/{id}/movimientos',         [\App\Http\Controllers\PrefabricadoController::class, 'movimientos'])->whereNumber('id');

    Route::get('/reserva/info',                          [ReservaController::class, 'info']);
    Route::get('/reserva/stock-lote',                    [ReservaController::class, 'stockLote']);
    Route::get('/reserva/resumen',                       [ReservaController::class, 'resumen']);
    // Lectura de inventario: cualquier usuario autenticado (vendedor consulta, supervisor gestiona)
    Route::get('/reserva/inventario',                    [ReservaController::class, 'inventario']);
    // Apartados de la Reserva (salas, bodegas…): dónde está cada cosa. Quién
    // puede qué lo revisa el controlador. 2026-12-24.
    Route::get('/reserva/secciones',                     [\App\Http\Controllers\ReservaSeccionController::class, 'index']);
    Route::post('/reserva/secciones',                    [\App\Http\Controllers\ReservaSeccionController::class, 'store']);
    Route::patch('/reserva/secciones/{id}',              [\App\Http\Controllers\ReservaSeccionController::class, 'update'])->whereNumber('id');
    Route::delete('/reserva/secciones/{id}',             [\App\Http\Controllers\ReservaSeccionController::class, 'destroy'])->whereNumber('id');
    Route::put('/reserva/secciones/producto/{productoId}',  [\App\Http\Controllers\ReservaSeccionController::class, 'repartirProducto'])->whereNumber('productoId');
    Route::put('/reserva/secciones/prefabricado/{id}',      [\App\Http\Controllers\ReservaSeccionController::class, 'repartirPrefabricado'])->whereNumber('id');

    Route::middleware('permiso:acceso_reserva')->group(function () {
        Route::post('/reserva/entrada',                  [ReservaController::class, 'entrada']);
        Route::post('/reserva/variante-entrada',         [ReservaController::class, 'entradaVariante']);
        Route::post('/reserva/salida',                   [ReservaController::class, 'salida']);
        Route::get('/reserva/movimientos/{productoId}',  [ReservaController::class, 'movimientos'])->whereNumber('productoId');
    });

    // Los nombres que sugieren los buscadores mientras se escribe. Quién puede
    // cada lista lo revisa el controlador, con la misma regla de la lista.
    Route::get('/buscador/{fuente}', [\App\Http\Controllers\BuscadorController::class, 'nombres']);

    // Productos
    Route::get('/productos',             [ProductoController::class, 'index']);
    Route::get('/productos/categorias',  [ProductoController::class, 'categorias']);
    // Renombrar una categoría cambia todas las tiendas y lo que dice Elena: solo supervisor.
    Route::get('/productos/categorias/gestion',    [ProductoController::class, 'gestionCategorias'])->middleware('role:supervisor');
    Route::post('/productos/categorias/renombrar', [ProductoController::class, 'renombrarCategoria'])->middleware('role:supervisor');
    Route::get('/productos/sugerencias', [ProductoController::class, 'sugerencias']);
    Route::get('/productos/unicos',      [ProductoController::class, 'unicosVendidos']);
    Route::post('/productos',            [ProductoController::class, 'store'])->middleware('permiso:crea_productos');
    Route::get('/productos/{id}',        [ProductoController::class, 'show']);
    // Precio, nombre, fotos y descripción: solo supervisor (dueño, 2026-11-14:
    // "lo pueden cambiar los supervisores"). Antes cualquier sesión, y el
    // precio es lo que cobra Nueva orden y lo que Elena le dice al cliente.
    // Precio, nombre y fotos: el permiso "editar catálogo" (fase 6). Los
    // supervisores lo traen; borrar productos sigue siendo solo de supervisor.
    Route::patch('/productos/{id}',      [ProductoController::class, 'update'])->middleware('permiso:edita_catalogo|edita_reserva');
    Route::delete('/productos/{id}',     [ProductoController::class, 'destroy'])->middleware('role:supervisor');
    // Cambia cómo se cuenta el stock en todas las tiendas: solo supervisor.
    Route::post('/productos/{id}/venta-por-juego', [ProductoController::class, 'ventaPorJuego'])->middleware('role:supervisor');

    // Clientes. Módulo Clientes (ModulosDeVenta); buscar, crear y abrir uno
    // también lo hace quien vende o cotiza, que escoge el cliente ahí mismo.
    Route::middleware('permiso:acceso_clientes|acceso_nueva_orden|acceso_cotizaciones')->group(function () {
        Route::get('/clientes',               [ClienteController::class, 'index']);
        Route::post('/clientes',              [ClienteController::class, 'store']);
        Route::get('/clientes/verificar-duplicado', [ClienteController::class, 'verificarDuplicado']);
        // whereNumber: /clientes/exportar va en el otro grupo, más abajo.
        Route::get('/clientes/{id}',          [ClienteController::class, 'show'])->whereNumber('id');
        Route::put('/clientes/{id}',          [ClienteController::class, 'update'])->whereNumber('id');
    });
    Route::middleware('permiso:acceso_clientes')->group(function () {
        Route::get('/clientes/exportar',      [ClienteController::class, 'exportar']);
        Route::get('/clientes/{id}/ordenes',  [ClienteController::class, 'ordenes']);
    });
    Route::delete('/clientes/{id}',       [ClienteController::class, 'destroy'])->middleware('role:supervisor');

    // Clientes de redes: quienes escribieron por WhatsApp/Instagram, con el nombre y
    // celular que le dieron a Elena (las fichas las crea el webhook de Redes). Mismo
    // permiso que el módulo Redes; los supervisores entran siempre.
    Route::middleware('permiso:acceso_redes,supervisor')->group(function () {
        Route::get('/clientes-redes',                   [ClienteRedController::class, 'index']);
        Route::post('/clientes-redes',                  [ClienteRedController::class, 'store'])->middleware('throttle:60,1');
        Route::get('/clientes-redes/{id}',              [ClienteRedController::class, 'show'])->whereNumber('id');
        Route::put('/clientes-redes/{id}',              [ClienteRedController::class, 'update'])->whereNumber('id');
        Route::post('/clientes-redes/{id}/convertir',   [ClienteRedController::class, 'convertir'])->whereNumber('id');
    });

    // Órdenes
    // La lista es el módulo Órdenes y crear es Nueva orden (ModulosDeVenta).
    // Abrir una orden por su número sigue con laPuedeVer: la abren también
    // producción, despacho y facturación desde sus pantallas.
    Route::get('/ordenes',              [OrdenController::class, 'index'])->middleware('permiso:acceso_ordenes');
    // Historial de las que borró un supervisor (va antes de /ordenes/{id}).
    Route::get('/ordenes-eliminadas',   [OrdenController::class, 'eliminadas']);
    // "¿Quisiste decir…?" del buscador. Antes de /ordenes/{id}, que si no se la come.
    Route::get('/ordenes/sugerencias',  [OrdenController::class, 'sugerenciasBusqueda'])->middleware('permiso:acceso_ordenes');
    // Los vendedores del filtro de la lista (los de las órdenes que uno ve).
    Route::get('/ordenes/vendedores',   [OrdenController::class, 'vendedoresDelFiltro'])->middleware('permiso:acceso_ordenes');
    Route::post('/ordenes',             [OrdenController::class, 'store'])->middleware(['throttle:20,1', 'permiso:acceso_nueva_orden']);
    Route::get('/ordenes/{id}',                         [OrdenController::class, 'show']);
    Route::patch('/ordenes/{id}',                       [OrdenController::class, 'update']);
    // Solo borradores: una orden confirmada se cancela, no se borra
    Route::delete('/ordenes/{id}',                      [OrdenController::class, 'destroy'])->whereNumber('id');
    Route::patch('/ordenes/{id}/estado',                [OrdenController::class, 'updateEstado']);
    Route::patch('/ordenes/{id}/revertir-entrega',      [OrdenController::class, 'revertirEntrega'])->whereNumber('id');
    // El cliente la recoge en la tienda (no va en el camión), o ya no.
    Route::patch('/ordenes/{id}/recoge-en-tienda',      [OrdenController::class, 'recogeEnTienda'])->whereNumber('id');
    Route::post('/ordenes/{id}/confirmar-cotizacion',   [OrdenController::class, 'confirmarCotizacion']);
    Route::post('/ordenes/{id}/completar-borrador',     [OrdenController::class, 'completarBorrador'])->middleware('permiso:acceso_nueva_orden');
    Route::get('/ordenes/{id}/para-continuar',          [OrdenController::class, 'paraContinuar'])->whereNumber('id');

    // Nueva orden a medio hacer, para seguirla en otro aparato (ver BorradorEnCursoController)
    Route::get('/borradores-en-curso/{clave}',    [\App\Http\Controllers\BorradorEnCursoController::class, 'show'])->where('clave', '[A-Za-z0-9:_\-]+');
    Route::put('/borradores-en-curso/{clave}',    [\App\Http\Controllers\BorradorEnCursoController::class, 'guardar'])->where('clave', '[A-Za-z0-9:_\-]+')->middleware('throttle:120,1');
    Route::delete('/borradores-en-curso/{clave}', [\App\Http\Controllers\BorradorEnCursoController::class, 'borrar'])->where('clave', '[A-Za-z0-9:_\-]+');

    // Anexo de garantías firmado en el sistema (ver AnexoGarantiaController)
    Route::post('/anexos',                    [\App\Http\Controllers\AnexoGarantiaController::class, 'crear'])->middleware('throttle:30,1');
    Route::get('/anexos/en-curso',            [\App\Http\Controllers\AnexoGarantiaController::class, 'enCurso']);
    // Los enlaces con la orden guardada que esperan firma o que ya firmaron y
    // falta crear la orden (Nueva orden los muestra arriba).
    Route::get('/anexos/sin-orden',           [\App\Http\Controllers\AnexoGarantiaController::class, 'sinOrden']);
    Route::get('/anexos/{id}',                [\App\Http\Controllers\AnexoGarantiaController::class, 'show'])->whereNumber('id');
    Route::post('/anexos/{id}/crear-orden',   [\App\Http\Controllers\AnexoGarantiaController::class, 'crearOrden'])->whereNumber('id')->middleware(['throttle:20,1', 'permiso:acceso_nueva_orden']);
    Route::patch('/anexos/{id}/crear-al-firmar', [\App\Http\Controllers\AnexoGarantiaController::class, 'cambiarCrearAlFirmar'])->whereNumber('id');
    Route::post('/ordenes/{id}/firma-remota', [\App\Http\Controllers\AnexoGarantiaController::class, 'enviarOrden'])->whereNumber('id')->middleware('throttle:30,1');
    Route::get('/ordenes/{id}/firma-remota',  [\App\Http\Controllers\AnexoGarantiaController::class, 'deOrden'])->whereNumber('id');
    Route::post('/anexos/{id}/anular',        [\App\Http\Controllers\AnexoGarantiaController::class, 'anular'])->whereNumber('id');
    Route::post('/anexos/{id}/enviar-email',  [\App\Http\Controllers\AnexoGarantiaController::class, 'enviarEmail'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('/anexos/{id}/pdf',            [\App\Http\Controllers\AnexoGarantiaController::class, 'pdf'])->whereNumber('id');
    Route::get('/anexos/{id}/declaracion/pdf', [\App\Http\Controllers\AnexoGarantiaController::class, 'pdfDeclaracion'])->whereNumber('id');
    // La ficha del mueble especial de una orden ya creada (lo que el cliente
    // aprueba en la declaración de diseños especiales).
    Route::patch('/orden-items/{id}/ficha-especial', [OrdenController::class, 'fichaEspecial'])->whereNumber('id');
    Route::get('/ordenes/{id}/pdf',                     [OrdenController::class, 'pdf']);
    // El cliente devuelve algo ya entregado y lo cambia por otra cosa: la
    // orden se reabre y el producto nuevo se agrega con la edición normal.
    Route::post('/ordenes/{id}/cambiar-producto',       [OrdenController::class, 'cambiarProducto'])->whereNumber('id');
    // La plata que el cliente tiene pagada de más: devolvérsela (supervisor)
    // y la lista de órdenes con saldo a favor (supervisor o facturación).
    Route::get('/ordenes/{id}/saldo-a-favor/destinos', [\App\Http\Controllers\SaldoAFavorController::class, 'destinos'])->whereNumber('id');
    // Conciliación bancaria (usuario, 2026-12-22). Quién: ConciliacionController::autorizar.
    Route::get('/cuentas-bancarias/para-pagar',                [\App\Http\Controllers\ConciliacionController::class, 'paraPagar']);
    Route::prefix('conciliacion')->group(function () {
        Route::get('/cuentas',                          [\App\Http\Controllers\ConciliacionController::class, 'cuentas']);
        Route::post('/cuentas',                         [\App\Http\Controllers\ConciliacionController::class, 'crearCuenta']);
        Route::patch('/cuentas/{id}',                   [\App\Http\Controllers\ConciliacionController::class, 'actualizarCuenta'])->whereNumber('id');
        Route::post('/cuentas/{id}/leer',               [\App\Http\Controllers\ConciliacionController::class, 'leer'])->whereNumber('id');
        Route::post('/cuentas/{id}/importar',           [\App\Http\Controllers\ConciliacionController::class, 'importar'])->whereNumber('id');
        Route::get('/cuentas/{id}/lineas',              [\App\Http\Controllers\ConciliacionController::class, 'lineas'])->whereNumber('id');
        Route::get('/cuentas/{id}/extractos',           [\App\Http\Controllers\ConciliacionController::class, 'extractos'])->whereNumber('id');
        Route::get('/sin-llegar',                       [\App\Http\Controllers\ConciliacionController::class, 'sinLlegar']);
        Route::get('/lineas/{id}/candidatos',           [\App\Http\Controllers\ConciliacionController::class, 'candidatos'])->whereNumber('id');
        Route::post('/lineas/{id}/confirmar',           [\App\Http\Controllers\ConciliacionController::class, 'confirmar'])->whereNumber('id');
        Route::post('/lineas/{id}/ignorar',             [\App\Http\Controllers\ConciliacionController::class, 'ignorar'])->whereNumber('id');
        Route::post('/lineas/{id}/soltar',              [\App\Http\Controllers\ConciliacionController::class, 'soltar'])->whereNumber('id');
    });
    Route::post('/ordenes/{id}/aplicar-saldo',          [\App\Http\Controllers\SaldoAFavorController::class, 'aplicar'])->whereNumber('id');
    Route::post('/ordenes/{id}/devolver-plata',         [\App\Http\Controllers\SaldoAFavorController::class, 'devolver'])->whereNumber('id');
    // El saldo a favor para usarlo de anticipo en Nueva orden.
    Route::get('/saldos-a-favor/para-usar',             [\App\Http\Controllers\SaldoAFavorController::class, 'paraUsar'])->middleware('permiso:acceso_nueva_orden');
    Route::get('/saldos-a-favor',                       [\App\Http\Controllers\SaldoAFavorController::class, 'index']);
    // Se vendió la medida sin escoger tela: aquí se escoge después.
    Route::post('/ordenes/{id}/items/{itemId}/definir-tela', [OrdenController::class, 'definirTela'])->whereNumber(['id', 'itemId']);
    // Acta de satisfacción firmada por quien recibió la entrega
    Route::get('/ordenes/{id}/acta-entrega',            [DespachoController::class, 'actaEntrega'])->whereNumber('id');
    // La hoja de entrega para imprimir: lo que va, el total y lo que se cobra.
    Route::get('/ordenes/{id}/orden-entrega',           [DespachoController::class, 'ordenEntrega'])->whereNumber('id');
    Route::post('/ordenes/{id}/reenviar-cotizacion',    [OrdenController::class, 'reenviarCotizacion']);
    Route::patch('/ordenes/{id}/fechas-entrega',        [OrdenController::class, 'asignarFechas']);

    // Numeración: convertir a serie (FV2/R) y corregir consecutivos. Solo
    // supervisor — el permiso se valida dentro del controlador.
    Route::get('/ordenes/{id}/numeracion',              [OrdenController::class, 'previsualizarNumeracion'])->whereNumber('id');
    Route::post('/ordenes/{id}/numeracion/convertir',   [OrdenController::class, 'convertirSerie'])->whereNumber('id');
    Route::patch('/ordenes/{id}/numeracion',            [OrdenController::class, 'cambiarNumero'])->whereNumber('id');
    Route::patch('/ordenes/{id}/fecha-venta',           [OrdenController::class, 'cambiarFechaVenta'])->whereNumber('id');
    // Lo que se le olvidó agregar a una orden ya entregada (solo super admin).
    Route::post('/ordenes/{id}/agregar-entregado',      [OrdenController::class, 'agregarProductoEntregado'])->whereNumber('id');
    // Antes de cancelar: qué órdenes se correrían si se anula sin dejar hueco.
    Route::get('/ordenes/{id}/anulacion',               [OrdenController::class, 'previsualizarAnulacion'])->whereNumber('id');
    // Antes de eliminar (solo supervisor): si se puede, qué se lleva y qué se correría.
    Route::get('/ordenes/{id}/eliminacion',             [OrdenController::class, 'previsualizarEliminacion'])->whereNumber('id');

    // Chat de la orden: dudas entre el vendedor y los supervisores
    Route::get('/ordenes/{id}/mensajes',  [OrdenMensajeController::class, 'index'])->whereNumber('id');

    // Fijar una orden para tenerla de primeras (marcador personal)
    Route::post('/ordenes/{id}/fijar',   [OrdenFijadaController::class, 'fijar'])->whereNumber('id');
    Route::delete('/ordenes/{id}/fijar', [OrdenFijadaController::class, 'quitar'])->whereNumber('id');
    Route::post('/ordenes/{id}/mensajes', [OrdenMensajeController::class, 'store'])->whereNumber('id');
    // Tiene el chat a la vista: sus avisos de este chat quedan leídos.
    Route::post('/ordenes/{id}/mensajes/visto', [OrdenMensajeController::class, 'visto'])->whereNumber('id');
    // El autor corrige o borra su mensaje (queda marcado con fecha y hora).
    Route::patch('/ordenes/{id}/mensajes/{mensajeId}',  [OrdenMensajeController::class, 'update'])->whereNumber(['id', 'mensajeId']);
    Route::delete('/ordenes/{id}/mensajes/{mensajeId}', [OrdenMensajeController::class, 'destroy'])->whereNumber(['id', 'mensajeId']);
    // Cuántos mensajes sin leer tiene cada orden (lista de Órdenes).
    Route::get('/mensajes-de-ordenes/sin-leer', [OrdenMensajeController::class, 'sinLeer']);
    // La burbuja flotante: los chats por contestar y "Marcar todos como leídos".
    Route::get('/mensajes-de-ordenes/pendientes', [OrdenMensajeController::class, 'pendientes']);
    Route::post('/mensajes-de-ordenes/visto',     [OrdenMensajeController::class, 'vistoTodos']);

    // Cotizaciones — propuestas de precio; no reservan stock ni generan comisión
    // Módulo Cotizaciones (ModulosDeVenta).
    Route::middleware('permiso:acceso_cotizaciones')->group(function () {
        Route::get('/cotizaciones',            [CotizacionController::class, 'index']);
        Route::post('/cotizaciones',           [CotizacionController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/cotizaciones/{id}',       [CotizacionController::class, 'show'])->whereNumber('id');
        Route::get('/cotizaciones/{id}/pdf',   [CotizacionController::class, 'pdf'])->whereNumber('id');
        Route::patch('/cotizaciones/{id}/estado', [CotizacionController::class, 'cambiarEstado'])->whereNumber('id');
        Route::post('/cotizaciones/{id}/enviar',    [CotizacionController::class, 'enviar'])->whereNumber('id');
        Route::post('/cotizaciones/{id}/verificar', [CotizacionController::class, 'verificar'])->whereNumber('id');
        Route::post('/cotizaciones/{id}/convertir', [CotizacionController::class, 'convertir'])->whereNumber('id');
        Route::delete('/cotizaciones/{id}',    [CotizacionController::class, 'destroy'])->whereNumber('id');
    });

    // Restauraciones
    Route::get('/restauraciones',  [RestauracionController::class, 'index'])->middleware('permiso:acceso_ordenes');
    Route::post('/restauraciones', [RestauracionController::class, 'store'])->middleware('permiso:acceso_nueva_orden');

    // Pagos
    Route::get('/ordenes/{id}/pagos',  [PagoController::class, 'index']);
    Route::post('/ordenes/{id}/pagos', [PagoController::class, 'store']);
    // Avisa si cobrar con ese método hace perder el descuento condicionado
    Route::post('/ordenes/{id}/verificar-pago', [PagoController::class, 'verificarPago']);
    // El anticipo de una orden que quedó sin él (se crea con $0, o viene de
    // una cotización): se registra desde editar, en plata, no en %.
    Route::post('/ordenes/{id}/anticipo',       [PagoController::class, 'registrarAnticipo'])->whereNumber('id');
    Route::patch('/pagos/{id}', [PagoController::class, 'update']);
    Route::post('/pagos/{id}/tomar-facturacion', [PagoController::class, 'tomarFacturacion']);
    Route::post('/pagos/{id}/marcar-facturada',  [PagoController::class, 'marcarFacturada']);

    // Cambios de dinero que pide un vendedor y aprueba un supervisor.
    Route::post('/ordenes/{id}/solicitudes-cambio/revisar', [SolicitudCambioController::class, 'revisar'])->whereNumber('id');
    Route::get('/ordenes/{id}/solicitudes-cambio',          [SolicitudCambioController::class, 'index'])->whereNumber('id');
    Route::post('/ordenes/{id}/solicitudes-cambio',         [SolicitudCambioController::class, 'store'])->whereNumber('id');
    Route::get('/solicitudes-cambio/supervisores',          [SolicitudCambioController::class, 'supervisores']);
    Route::post('/solicitudes-cambio/{id}/cancelar',        [SolicitudCambioController::class, 'cancelar'])->whereNumber('id');
    Route::middleware('role:supervisor')->group(function () {
        Route::post('/solicitudes-cambio/{id}/aprobar',     [SolicitudCambioController::class, 'aprobar'])->whereNumber('id');
        Route::post('/solicitudes-cambio/{id}/rechazar',    [SolicitudCambioController::class, 'rechazar'])->whereNumber('id');
    });

    // Subida de archivos
    Route::post('/upload/foto', [UploadController::class, 'foto']);
    // Videos cortos (bocetos, garantías): el celular los sube directo a Cloudinary.
    Route::post('/upload/firma-video', [UploadController::class, 'firmaVideo']);

    // Inventario
    Route::get('/inventario',                              [InventarioController::class, 'index'])->middleware('permiso:acceso_inventario');
    Route::get('/inventario/desglose-variantes',           [InventarioController::class, 'desgloseVariantes']);
    Route::get('/inventario/resumen-categoria',            [InventarioController::class, 'resumenCategoria']);
    Route::get('/inventario/{productoId}/movimientos',     [InventarioController::class, 'movimientos'])->whereNumber('productoId');
    // Kardex: cada entrada, salida y apartado con su saldo y su documento (RegistroKardex).
    Route::get('/inventario/{productoId}/kardex',          [\App\Http\Controllers\KardexController::class, 'producto'])->whereNumber('productoId');
    Route::get('/inventario/{productoId}/reservas',        [InventarioController::class, 'reservas'])->whereNumber('productoId');
    // Auditoría de todo el catálogo: el controlador exige supervisor (ve
    // reservas de cualquier tienda, no solo la propia).
    Route::get('/inventario/descuadres',                    [InventarioController::class, 'descuadres']);
    Route::post('/inventario/descuadres/corregir',          [InventarioController::class, 'corregirDescuadre']);
    // Entrada y salida de stock: vendedor puede operar en su propia tienda (controllers validan tienda_id)
    Route::middleware('role:supervisor,vendedor')->group(function () {
        Route::post('/inventario/entrada',                             [InventarioController::class, 'entrada']);
        Route::post('/inventario/salida',                              [InventarioController::class, 'salida']);
    });
    // Stock por variante: además, quien tiene la Reserva mueve el de la
    // fábrica (usuario, 2026-12-04). La tienda la revisa QuienMueveStock.
    Route::middleware('permiso:acceso_reserva,supervisor,vendedor')->group(function () {
        Route::post('/inventario/variantes/entrada',                   [VarianteController::class, 'entrada']);
        Route::post('/inventario/variantes/salida',                    [VarianteController::class, 'salida']);
        Route::post('/inventario/variante-configs/salida',             [ProductoVarianteConfigController::class, 'salidaConfig']);
        Route::post('/inventario/variante-combinaciones/salida',       [ProductoVarianteConfigController::class, 'salidaCombinacion']);
    });

    // Vendedores-tienda — usado para seleccionar validadores en surtidos y traslados
    Route::get('/inventario/vendedores-tienda/{tiendaId}', [SurtidoController::class, 'vendedoresTienda'])->whereNumber('tiendaId');

    // Surtir — accesible para cualquiera con el rol o con acceso_surtir (guarda
    // adentro del controlador: la columna acceso_surtir no la sabe leer el
    // middleware `role:`, que solo compara el rol).
    Route::get('/inventario/surtidos/pendientes',          [SurtidoController::class, 'pendientes']);
    Route::patch('/inventario/surtido-tiendas/{id}/aceptar', [SurtidoController::class, 'aceptar']);
    Route::patch('/inventario/surtido-tiendas/{id}/rechazar', [SurtidoController::class, 'rechazar']);
    Route::post('/inventario/surtir',                          [SurtidoController::class, 'crear']);
    Route::get('/inventario/surtidos',                         [SurtidoController::class, 'index']);
    Route::get('/inventario/surtidos/{id}',                    [SurtidoController::class, 'show'])->whereNumber('id');
    Route::post('/inventario/surtidos/{id}/cancelar',          [SurtidoController::class, 'cancelar'])->whereNumber('id');
    // La remisión que acompaña la mercancía y se firma al descargarla.
    Route::get('/inventario/surtidos/{id}/pdf',                [SurtidoController::class, 'pdf'])->whereNumber('id');
    Route::get('/inventario/recomendaciones',                  [SurtidoController::class, 'recomendaciones']);

    // Traslados entre tiendas (mismo criterio, con guardas en el controlador)
    Route::get('/inventario/traslados/pendientes',                   [TrasladoController::class, 'pendientes']);
    Route::get('/inventario/traslados/stock-tienda/{tiendaId}',      [TrasladoController::class, 'stockTienda'])->whereNumber('tiendaId');
    // Crear un traslado pide el permiso Traslado (fase 7; antes no pedía nada).
    // Aceptar o rechazar sigue siendo de quien lo recibe.
    Route::post('/inventario/traslados',                             [TrasladoController::class, 'crear'])->middleware('permiso:acceso_traslado');
    Route::get('/inventario/traslados',                              [TrasladoController::class, 'index']);
    Route::patch('/inventario/traslados/{id}/aceptar',               [TrasladoController::class, 'aceptar'])->whereNumber('id');
    Route::patch('/inventario/traslados/{id}/rechazar',              [TrasladoController::class, 'rechazar'])->whereNumber('id');

    // Promociones por tienda: las programa un supervisor; Nueva orden lee las
    // que corren hoy en la tienda de la venta.
    Route::get('/promociones/vigentes', [PromocionController::class, 'vigentes']);

    // El precio de una venta lo calcula el servidor (MotorDePrecios): misma
    // cuenta que Nueva orden, en un solo sitio. Solo calcula.
    Route::post('/precios/cotizar', [\App\Http\Controllers\PrecioController::class, 'cotizar'])
        ->middleware('permiso:acceso_nueva_orden|acceso_cotizaciones|acceso_ordenes');

    // Los números del Inicio (IndicadoresInicio): cada sección sale de los
    // permisos de quien pregunta, así que no lleva middleware propio.
    Route::get('/inicio/indicadores', [\App\Http\Controllers\InicioController::class, 'indicadores']);
    Route::middleware('role:supervisor')->group(function () {
        Route::get('/promociones',            [PromocionController::class, 'index']);
        Route::post('/promociones',           [PromocionController::class, 'store']);
        Route::patch('/promociones/{id}',     [PromocionController::class, 'update'])->whereNumber('id');
        Route::delete('/promociones/{id}',    [PromocionController::class, 'destroy'])->whereNumber('id');
    });

    // Variantes de producto (tela/color)
    Route::get('/variantes/telas',         [VarianteController::class, 'telas']);
    Route::get('/productos/{id}/variantes',  [VarianteController::class, 'index']);
    // Telas y medidas de una página de tarjetas (Inventario, Reserva), de una vez.
    Route::get('/inventario/detalle-tarjetas', [VarianteController::class, 'detalleTarjetas']);
    Route::get('/productos/{id}/variantes/{varianteId}/uso', [VarianteController::class, 'uso'])->whereNumber(['id', 'varianteId']);
    // Crear la variante (tela/medida) también desde la Reserva.
    Route::post('/productos/{id}/variantes', [VarianteController::class, 'store'])
        ->middleware('permiso:acceso_reserva,supervisor,vendedor');
    Route::middleware('role:supervisor,vendedor')->group(function () {
        Route::delete('/productos/{id}/variantes/{varianteId}', [VarianteController::class, 'destroy'])->whereNumber(['id', 'varianteId']);
    });

    // Inventario de telas físicas (metros)
    Route::get('/inventario-telas',                [InventarioTelaController::class, 'index']);
    Route::get('/inventario-telas/proveedores',    [InventarioTelaController::class, 'proveedores']);
    Route::get('/inventario-telas/validar',        [InventarioTelaController::class, 'validar']);
    Route::post('/inventario-telas/recargar',      [InventarioTelaController::class, 'recargar']);
    // Descontar: por el permiso "descontar telas", no por llamarse Costurero
    // (fase 5). Los costureros de antes siguen entrando.
    Route::middleware('permiso:acceso_telas,supervisor,costurero')->group(function () {
        Route::post('/inventario-telas/descontar', [InventarioTelaController::class, 'descontar']);
    });

    // Cuánta tela lleva cada producto tapizado, y el interruptor para que
    // las ventas la aparten y la descuenten solas.
    Route::get('/telas/consumo', [ConsumoTelaController::class, 'index']);
    Route::middleware('role:supervisor')->group(function () {
        Route::put('/telas/consumo',        [ConsumoTelaController::class, 'guardar']);
        Route::put('/telas/consumo/activo', [ConsumoTelaController::class, 'activar']);
    });

    // Catálogo de telas (marca → tipo → color)
    Route::get('/catalogo-telas', [CatalogoTelaController::class, 'index']);
    Route::middleware('role:supervisor')->group(function () {
        Route::post('/catalogo-telas',              [CatalogoTelaController::class, 'store']);
        Route::post('/catalogo-telas/batch',        [CatalogoTelaController::class, 'storeBatch']);
        Route::patch('/catalogo-telas/{id}',        [CatalogoTelaController::class, 'update'])->whereNumber('id');
        Route::delete('/catalogo-telas/{id}',       [CatalogoTelaController::class, 'destroy'])->whereNumber('id');
    });

    // Variante configs por producto (asignación de tipos a productos con precio)
    Route::get('/productos/{id}/variante-configs',       [ProductoVarianteConfigController::class, 'index'])->whereNumber('id');
    Route::get('/productos/{id}/variante-combinaciones', [ProductoVarianteConfigController::class, 'indexCombinaciones'])->whereNumber('id');
    Route::post('/inventario/variante-configs/entrada',        [ProductoVarianteConfigController::class, 'entrada']);
    Route::post('/inventario/variante-combinaciones/entrada',  [ProductoVarianteConfigController::class, 'entradaCombinacion']);
    Route::middleware('role:supervisor')->group(function () {
        Route::post('/productos/{id}/variante-configs', [ProductoVarianteConfigController::class, 'upsert'])->whereNumber('id');
        Route::get('/productos/{id}/variante-configs/tipo/{tipoId}/usos', [ProductoVarianteConfigController::class, 'usosTipo'])->whereNumber(['id', 'tipoId']);
        Route::delete('/productos/{id}/variante-configs/tipo/{tipoId}', [ProductoVarianteConfigController::class, 'destroyTipo'])->whereNumber(['id', 'tipoId']);
    });

    // Tipos de variante configurables (Alerones, Color, Tipo de madera…)
    Route::get('/tipos-variante', [TipoVarianteController::class, 'index']);
    Route::middleware('role:supervisor')->group(function () {
        Route::post('/tipos-variante',                          [TipoVarianteController::class, 'store']);
        Route::patch('/tipos-variante/{id}',                    [TipoVarianteController::class, 'update'])->whereNumber('id');
        Route::get('/tipos-variante/opciones/{id}/usos',        [TipoVarianteController::class, 'usosOpcion'])->whereNumber('id');
        Route::get('/tipos-variante/{id}/usos',                 [TipoVarianteController::class, 'usosTipo'])->whereNumber('id');
        Route::delete('/tipos-variante/{id}',                   [TipoVarianteController::class, 'destroy'])->whereNumber('id');
        Route::patch('/tipos-variante/opciones/{id}',           [TipoVarianteController::class, 'updateOpcion'])->whereNumber('id');
        Route::post('/tipos-variante/{id}/opciones',            [TipoVarianteController::class, 'storeOpciones'])->whereNumber('id');
        Route::delete('/tipos-variante/opciones/{id}',          [TipoVarianteController::class, 'destroyOpcion'])->whereNumber('id');
    });

    // Notificaciones (todos los roles, filtrado por rol en el controlador)
    Route::get('/notificaciones',              [NotificacionController::class, 'index']);
    Route::patch('/notificaciones/leer-todas', [NotificacionController::class, 'marcarTodas']);
    Route::get('/notificaciones/{id}',        [NotificacionController::class, 'show'])->whereNumber('id');
    Route::patch('/notificaciones/{id}/leida', [NotificacionController::class, 'marcarLeida']);
    Route::delete('/notificaciones/todas',     [NotificacionController::class, 'eliminarTodas']);
    Route::delete('/notificaciones/{id}',      [NotificacionController::class, 'eliminar']);

    // Lista de asesores activos (para co-vendedor en ventas compartidas)
    Route::get('/asesores', [UsuarioController::class, 'asesores']);

    // Usuarios (solo supervisor)
    Route::middleware('role:supervisor')->group(function () {
        // Va a reemplazar a alguien en otra tienda, o a apoyar (Trabajadores →
        // ficha). Ver UsuarioReemplazoController. La ruta literal va primero.
        Route::get('/usuarios/reemplazos/equipo',                       [\App\Http\Controllers\UsuarioReemplazoController::class, 'equipo']);
        Route::get('/usuarios/{id}/reemplazos',                         [\App\Http\Controllers\UsuarioReemplazoController::class, 'index'])->whereNumber('id');
        Route::post('/usuarios/{id}/reemplazos',                        [\App\Http\Controllers\UsuarioReemplazoController::class, 'store'])->whereNumber('id');
        Route::patch('/usuarios/{id}/reemplazos/{rid}',                 [\App\Http\Controllers\UsuarioReemplazoController::class, 'update'])->whereNumber(['id', 'rid']);
        Route::post('/usuarios/{id}/reemplazos/{rid}/ya-volvio',        [\App\Http\Controllers\UsuarioReemplazoController::class, 'yaVolvio'])->whereNumber(['id', 'rid']);
        Route::delete('/usuarios/{id}/reemplazos/{rid}',                [\App\Http\Controllers\UsuarioReemplazoController::class, 'destroy'])->whereNumber(['id', 'rid']);

        Route::get('/usuarios',                      [UsuarioController::class, 'index']);
        Route::get('/usuarios/{id}',                 [UsuarioController::class, 'show']);
        Route::post('/usuarios',                     [UsuarioController::class, 'store']);
        Route::put('/usuarios/{id}',                 [UsuarioController::class, 'update']);
        Route::patch('/usuarios/{id}/toggle-activo', [UsuarioController::class, 'toggleActivo']);
        Route::post('/usuarios/{id}/reset-password', [UsuarioController::class, 'resetPassword'])->middleware('clave');
        // Que entre con su correo de verdad: cambia con qué entra, por eso pide la contraseña.
        Route::post('/usuarios/{id}/invitacion',   [\App\Http\Controllers\InvitacionCuentaController::class, 'store'])->whereNumber('id')->middleware('clave');
        Route::delete('/usuarios/{id}/invitacion', [\App\Http\Controllers\InvitacionCuentaController::class, 'destroy'])->whereNumber('id');
        Route::delete('/usuarios/{id}/dos-pasos', [\App\Http\Controllers\SegundoPasoController::class, 'quitarA'])->whereNumber('id')->middleware('clave');
        // Qué grupos de avisos le llegan (ver App\Support\TiposNotificacion)
        Route::get('/usuarios/{id}/notificaciones',  [\App\Http\Controllers\NotificacionesUsuarioController::class, 'show'])->whereNumber('id');
        Route::put('/usuarios/{id}/notificaciones',  [\App\Http\Controllers\NotificacionesUsuarioController::class, 'update'])->whereNumber('id');
    });

    // Producción — listado y gestión (supervisor y vendedor)
    Route::get('/produccion',        [ProduccionController::class, 'index']);
    // Cuántas piezas hay en cada paso, para el filtro por paso (2026-12-23).
    Route::get('/produccion/por-paso', [ProduccionController::class, 'porPaso']);
    // Fabricar contra stock: crea una producción para la Reserva de Fábrica.
    Route::post('/produccion/producir', [ProduccionController::class, 'producir']);
    // Programación de producción (2026-12-22): el plan del taller por día o semana.
    // Se programa desde Producir (`programar`); aquí se ve, se mueve y se arranca.
    Route::get('/produccion/programaciones',                  [\App\Http\Controllers\ProgramacionProduccionController::class, 'index']);
    Route::get('/produccion/programaciones/{id}',             [\App\Http\Controllers\ProgramacionProduccionController::class, 'show'])->whereNumber('id');
    Route::patch('/produccion/programaciones/{id}',           [\App\Http\Controllers\ProgramacionProduccionController::class, 'update'])->whereNumber('id');
    Route::delete('/produccion/programaciones/{id}',          [\App\Http\Controllers\ProgramacionProduccionController::class, 'destroy'])->whereNumber('id');
    Route::post('/produccion/programaciones/{id}/arrancar',   [\App\Http\Controllers\ProgramacionProduccionController::class, 'arrancarTodo'])->whereNumber('id');
    Route::get('/produccion/programaciones/{id}/pdf',         [\App\Http\Controllers\ProgramacionProduccionController::class, 'pdf'])->whereNumber('id');
    Route::post('/produccion/{id}/arrancar-programada',       [\App\Http\Controllers\ProgramacionProduccionController::class, 'arrancarPieza'])->whereNumber('id');
    Route::patch('/produccion/{id}/programa',                 [\App\Http\Controllers\ProgramacionProduccionController::class, 'cambiarPieza'])->whereNumber('id');
    Route::patch('/produccion/{id}', [ProduccionController::class, 'update'])->whereNumber('id');
    // Cancelado que el cliente vuelve a querer, y cancelado que sale de la orden (2026-11-17).
    Route::post('/produccion/{id}/descancelar',        [ProduccionController::class, 'descancelar'])->whereNumber('id');
    Route::post('/produccion/{id}/quitar-de-la-orden', [ProduccionController::class, 'quitarDeLaOrden'])->whereNumber('id');
    // Borrar del tablero una pieza cancelada que ya no espera nadie (2026-11-20).
    Route::delete('/produccion/{id}',                  [ProduccionController::class, 'destroy'])->whereNumber('id');

    // Carga de trabajo: órdenes por entregar, piezas sin arrancar, cola de
    // cada paso. Solo lee (ver App\Services\CargaDeTrabajo).
    Route::get('/carga-trabajo', [\App\Http\Controllers\CargaTrabajoController::class, 'index']);

    // Orden de producción de cada pieza, lo que de verdad se gastó y el costo real contra el
    // estimado (auditoría ERP, Fase 2 paso 3; 2026-12-22). Los permisos los revisa el controlador.
    Route::get('/produccion/{id}/orden-produccion',     [\App\Http\Controllers\OrdenProduccionController::class, 'show'])->whereNumber('id');
    Route::get('/produccion/{id}/orden-produccion/pdf', [\App\Http\Controllers\OrdenProduccionController::class, 'pdf'])->whereNumber('id');
    Route::get('/produccion/sugerido',                  [\App\Http\Controllers\ReabastecimientoController::class, 'fabricar']);
    Route::get('/produccion/materiales',                [\App\Http\Controllers\OrdenProduccionController::class, 'materiales']);
    Route::post('/produccion/{id}/consumo',             [\App\Http\Controllers\OrdenProduccionController::class, 'consumo'])->whereNumber('id');
    Route::get('/costos/costo-real',                    [\App\Http\Controllers\OrdenProduccionController::class, 'informe']);
    Route::put('/costos/costo-real/ajustes',            [\App\Http\Controllers\OrdenProduccionController::class, 'guardarAjustes']);

    // Producción — flujo de pasos (ebanista y tapicero-supervisor)
    Route::get('/produccion/mis-pasos',                        [ProduccionController::class, 'misPasos']);
    Route::get('/produccion/historial-pasos',                  [ProduccionController::class, 'historialPasos']);
    Route::get('/produccion/trabajadores',                     [ProduccionController::class, 'trabajadores']);
    Route::patch('/produccion/pasos/{id}/completar',           [ProduccionController::class, 'completarPaso'])->whereNumber('id');
    // Apuntar quién está haciendo el paso sin cerrarlo todavía.
    Route::patch('/produccion/pasos/{id}/trabajadores',        [ProduccionController::class, 'asignarTrabajadores'])->whereNumber('id');
    Route::patch('/produccion/pasos/{id}/devolver',            [ProduccionController::class, 'devolverPaso'])->whereNumber('id');

    // Devolver al taller una pieza que ya salió de él y todavía no se entrega:
    // se elige a qué paso vuelve y cuáles se rehacen. El GET trae esas
    // opciones, que es lo que la pantalla de Despacho no tiene a mano.
    Route::get('/produccion/{id}/retorno',   [ProduccionController::class, 'opcionesRetorno'])->whereNumber('id');
    Route::patch('/produccion/{id}/retorno', [ProduccionController::class, 'regresarAlTaller'])->whereNumber('id');

    // El despacho ya no es un módulo: es el último paso, y se cierra desde
    // "Mis pasos" como cualquier otro.

    // Stats — ambos roles (vendedor ve solo lo suyo, supervisor ve todo)
    Route::prefix('stats')->group(function () {
        Route::get('/panel',            [StatsController::class, 'panel']);
        Route::get('/tendencia',        [StatsController::class, 'tendencia']);
        Route::get('/productos',        [StatsController::class, 'productos']);
        Route::get('/productos/tipos',  [StatsController::class, 'productosTipos']);
        Route::get('/categorias',      [StatsController::class, 'categorias']);
        Route::get('/cartera',          [StatsController::class, 'cartera']);
        // Módulo Estadísticas (ModulosDeVenta).
        Route::get('/vendedores/me',    [StatsController::class, 'statsMe'])->middleware('permiso:acceso_estadisticas');
        // Las tarjetas de tienda de Reportes, pero solo de las tiendas de quien
        // pregunta: para "Mis estadísticas", donde el vendedor no entra a Reportes.
        Route::get('/mis-tiendas',      [StatsController::class, 'misTiendas'])->middleware('permiso:acceso_estadisticas');
        Route::get('/conductor',        [StatsController::class, 'statsConductor']);

        // Toda la empresa: supervisor, o quien tiene Reportes
        Route::middleware('permiso:acceso_reportes')->group(function () {
            Route::get('/tiendas',          [StatsController::class, 'tiendas']);
            Route::get('/vendedores',       [StatsController::class, 'vendedores']);
            Route::get('/vendedor/{id}',    [StatsController::class, 'statsVendedor']);
            Route::get('/conductores',      [StatsController::class, 'conductores']);
        });
    });

    // Finanzas — lo que entra y lo que sale de la empresa (docs/PROYECTO.md §6.18b).
    // Va solo con su bandera, sea cual sea el rol (usuario, 2026-12-18; antes además supervisor).
    // Ojo con el orden: las rutas literales antes de las de {id}.
    Route::middleware('permiso:acceso_finanzas')->prefix('finanzas')->group(function () {
        Route::get('/resumen',            [FinanzasController::class, 'resumen']);
        Route::get('/estado-resultados',  [FinanzasController::class, 'estadoResultados']);
        Route::get('/flujo-caja',         [FinanzasController::class, 'flujoCaja']);
        // Lo que entra por cada medio y el registro de cada entrada (también en Reportes).
        Route::get('/entradas',           [\App\Http\Controllers\EntradasController::class, 'finanzas']);
        Route::get('/calendario',         [FinanzasController::class, 'calendario']);
        Route::get('/proyeccion',         [FinanzasController::class, 'proyeccion']);
        Route::get('/por-tienda',         [FinanzasController::class, 'porTienda']);
        Route::get('/por-canal',          [FinanzasController::class, 'porCanal']);
        Route::get('/cierres',            [FinanzasController::class, 'cierres']);
        Route::post('/cierres',           [FinanzasController::class, 'cerrarMes']);
        Route::post('/cierres/{mes}/reabrir', [FinanzasController::class, 'reabrirMes'])->where('mes', '\d{4}-\d{2}');

        // Facturas de proveedores a crédito.
        Route::get('/cuentas-por-pagar',               [CuentaPorPagarController::class, 'index']);
        Route::post('/cuentas-por-pagar',              [CuentaPorPagarController::class, 'store']);
        Route::post('/cuentas-por-pagar/{id}/pagar',   [CuentaPorPagarController::class, 'pagar'])->whereNumber('id');
        Route::post('/cuentas-por-pagar/{id}/anular',  [CuentaPorPagarController::class, 'anular'])->whereNumber('id');
        Route::get('/exportar',           [FinanzasController::class, 'exportar']);
        Route::get('/ajustes',            [FinanzasController::class, 'ajustes']);
        Route::put('/ajustes',            [FinanzasController::class, 'guardarAjustes']);

        Route::get('/categorias',         [CategoriaGastoController::class, 'index']);
        Route::post('/categorias',        [CategoriaGastoController::class, 'store']);
        Route::patch('/categorias/{id}',  [CategoriaGastoController::class, 'update'])->whereNumber('id');
        Route::get('/presupuesto',        [CategoriaGastoController::class, 'presupuesto']);
        Route::put('/presupuesto',        [CategoriaGastoController::class, 'guardarPresupuesto']);

        Route::get('/recurrentes',        [GastoRecurrenteController::class, 'index']);
        Route::post('/recurrentes',       [GastoRecurrenteController::class, 'store'])->middleware('throttle:30,1');
        Route::patch('/recurrentes/{id}', [GastoRecurrenteController::class, 'update'])->whereNumber('id');

        Route::get('/gastos/pendientes',  [GastoController::class, 'pendientes']);
        Route::post('/gastos/omitir',     [GastoController::class, 'omitir'])->middleware('throttle:30,1');
        Route::get('/gastos',             [GastoController::class, 'index']);
        Route::post('/gastos',            [GastoController::class, 'store'])->middleware('throttle:60,1');
        Route::patch('/gastos/{id}',      [GastoController::class, 'update'])->whereNumber('id');
        Route::post('/gastos/{id}/anular', [GastoController::class, 'anular'])->whereNumber('id');
    });

    // Reportes
    Route::prefix('reportes')->group(function () {
        Route::get('/retrasos', [ReporteController::class, 'retrasos']);
        Route::get('/exportar', [ReporteController::class, 'exportar']);

        Route::middleware('permiso:acceso_reportes')->group(function () {
            Route::get('/ventas',                    [ReporteController::class, 'ventas']);
            Route::get('/vendedores',                [ReporteController::class, 'vendedores']);
            Route::get('/productos-top',             [ReporteController::class, 'productosTop']);
            Route::get('/pendientes',                [ReporteController::class, 'pendientes']);
            Route::get('/interesados',               [ReporteController::class, 'interesados']);
            Route::get('/canales',                   [ReporteController::class, 'canalVentas']);
            Route::get('/entradas',                  [\App\Http\Controllers\EntradasController::class, 'reportes']);
            // El Tablero: los números del negocio (antes en el Inicio, usuario 2026-12-23).
            Route::get('/tablero',                   [\App\Http\Controllers\InicioController::class, 'tablero']);
            Route::get('/tablero/correo',            [\App\Http\Controllers\InicioController::class, 'correo']);
            Route::put('/tablero/correo',            [\App\Http\Controllers\InicioController::class, 'guardarCorreo']);
            Route::get('/resumen-mensual',           [ReporteController::class, 'resumenMensual']);
            Route::get('/resumen-mensual/exportar',  [ReporteController::class, 'exportarResumenMensual']);
        });
    });

    // ── Camiones ─────────────────────────────────────────────────────────────
    Route::get('/camiones', [CamionController::class, 'index']);
    Route::middleware('role:supervisor')->group(function () {
        Route::post('/camiones',             [CamionController::class, 'store']);
        Route::patch('/camiones/{camion}',   [CamionController::class, 'update']);
    });

    // ── Despacho ─────────────────────────────────────────────────────────────
    Route::prefix('despacho')->group(function () {
        // Público autenticado (supervisor, vendedor, conductor)
        Route::get('/por-orden/{ordenId}', [DespachoController::class, 'porOrden']);
        // Todas las entregas que ya se hicieron de la orden (puede haber varias).
        Route::get('/entregas-de/{ordenId}', [DespachoController::class, 'entregasDe'])->whereNumber('ordenId');
        // Deshacer UNA entrega hecha por error (parcial o completa, directa o
        // de ruta). Supervisor, o quien la hizo en las primeras 24 horas.
        Route::post('/entregas/{despachoItemId}/deshacer', [DespachoController::class, 'deshacerEntrega'])
            ->whereNumber('despachoItemId')->middleware('throttle:20,1');

        // Antes era solo supervisor; ahora hace falta el permiso, que el
        // supervisor trae de por defecto en el respaldo de la migración.
        Route::middleware('permiso:acceso_despacho')->group(function () {
            Route::get('/cola',          [DespachoController::class, 'cola']);
            // Solo el número, para el menú (la cola entera se pide al entrar).
            Route::get('/cola/conteo',   [DespachoController::class, 'conteoCola']);
            Route::get('/asignados',     [DespachoController::class, 'asignados']);
            Route::post('/asignar',      [DespachoController::class, 'asignar']);
            Route::get('/conductores',   [DespachoController::class, 'conductores']);
            Route::get('/historial',     [DespachoController::class, 'historial']);
            // Rutas (borradores)
            Route::patch('/{id}/reprogramar',                   [DespachoController::class, 'reprogramarRuta'])->whereNumber('id');
            Route::get('/rutas',                                [DespachoController::class, 'rutas']);
            Route::post('/rutas',                               [DespachoController::class, 'crearRuta']);
            Route::patch('/rutas/{id}',                         [DespachoController::class, 'actualizarRuta'])->whereNumber('id');
            Route::delete('/rutas/{id}',                        [DespachoController::class, 'eliminarRuta'])->whereNumber('id');
            Route::post('/rutas/{id}/ordenes',                  [DespachoController::class, 'agregarOrdenARuta'])->whereNumber('id');
            Route::delete('/rutas/{id}/ordenes/{itemId}',       [DespachoController::class, 'quitarOrdenDeRuta'])->whereNumber('id')->whereNumber('itemId');
            // El flete de un viaje extra ya programado (entrega por partes).
            Route::patch('/entregas/{despachoItemId}/flete',    [DespachoController::class, 'fijarFlete'])->whereNumber('despachoItemId');
            // La nota de una parada, también con la ruta ya enviada.
            Route::patch('/entregas/{despachoItemId}/nota',     [DespachoController::class, 'fijarNota'])->whereNumber('despachoItemId');
            Route::patch('/rutas/{id}/reordenar',               [DespachoController::class, 'reordenarRuta'])->whereNumber('id');
            Route::patch('/rutas/{id}/enviar',                  [DespachoController::class, 'enviarRuta'])->whereNumber('id');
            Route::get('/{id}',          [DespachoController::class, 'show'])->whereNumber('id');
        });

        // Conductor (autenticado)
        Route::patch('/mis-entregas/rutas/{despachoId}/iniciar', [DespachoController::class, 'iniciarRuta'])->whereNumber('despachoId');
        // La hoja de ruta para imprimir: paradas, productos y cobros.
        Route::get('/{id}/hoja-ruta',                        [DespachoController::class, 'hojaRuta'])->whereNumber('id');
        // Las órdenes de entrega de todas las paradas, una por hoja, en un PDF.
        Route::get('/{id}/ordenes-entrega',                  [DespachoController::class, 'ordenesEntregaDeRuta'])->whereNumber('id');
        Route::get('/mis-entregas',                          [DespachoController::class, 'misEntregas']);
        Route::get('/mis-entregas/historial',                [DespachoController::class, 'misHistorial']);
        Route::get('/mis-entregas/{despachoItemId}',         [DespachoController::class, 'showEntrega']);
        // Qué va en esta entrega, antes de entregarla: es lo que imprime la orden de entrega.
        Route::patch('/mis-entregas/{despachoItemId}/lineas', [DespachoController::class, 'fijarLineasEntrega']);
        Route::post('/mis-entregas/{despachoItemId}/pago',   [DespachoController::class, 'registrarPago']);
        Route::patch('/mis-entregas/{despachoItemId}/entregar', [DespachoController::class, 'entregar']);

        // Entrega directa: el vendedor/supervisor dueño de la orden entrega
        // sin ruta ni conductor. Abre un despacho sintético y de ahí sigue
        // por los endpoints de arriba (showEntrega/pago/entregar).
        Route::middleware('permiso:acceso_entregas')->group(function () {
            Route::post('/entrega-directa',             [DespachoController::class, 'crearEntregaDirecta']);
            Route::delete('/entrega-directa/{ordenId}', [DespachoController::class, 'cancelarEntregaDirecta'])->whereNumber('ordenId');
        });
    });

    // Materiales (catálogo maestro). Son precios de costo: leerlos y editarlos
    // pide acceso_costos (el ebanista sigue automático), igual que las fichas.
    Route::middleware('permiso:acceso_costos,ebanista')->group(function () {
        Route::get('/materiales',               [MaterialController::class, 'index']);
        // Colores para marcar materiales y su significado (literal: antes de {material})
        Route::get('/materiales/colores',       [MaterialController::class, 'colores']);
        Route::put('/materiales/colores',       [MaterialController::class, 'guardarColores']);
        // Existencias de materias primas (Fase 2 de la auditoría ERP)
        Route::get('/materiales/existencias',   [\App\Http\Controllers\ExistenciaMaterialController::class, 'index']);
        Route::put('/materiales/consumo-automatico', [\App\Http\Controllers\ExistenciaMaterialController::class, 'automatico'])->middleware('role:supervisor');
        Route::patch('/materiales/{material}/existencias', [\App\Http\Controllers\ExistenciaMaterialController::class, 'configurar']);
        Route::get('/materiales/{material}/movimientos',   [\App\Http\Controllers\ExistenciaMaterialController::class, 'movimientos']);
        Route::post('/materiales/{material}/movimientos',  [\App\Http\Controllers\ExistenciaMaterialController::class, 'mover']);
        Route::get('/materiales/{material}/usos', [MaterialController::class, 'usos']);
        Route::get('/materiales/{material}/historial', [MaterialController::class, 'historial']);
        Route::post('/materiales',             [MaterialController::class, 'store']);
        Route::patch('/materiales/{material}', [MaterialController::class, 'update']);
        // Pasar el material a otro solo en las fichas escogidas (el viejo se queda)
        Route::post('/materiales/{material}/reemplazar', [MaterialController::class, 'reemplazar']);
    });
    Route::middleware(['role:supervisor', 'permiso:acceso_costos'])->group(function () {
        Route::post('/materiales/importar',      [MaterialController::class, 'importar']);
        // Borrar = archivar; desde "Archivados" se devuelve
        Route::delete('/materiales/{material}',  [MaterialController::class, 'destroy']);
        Route::post('/materiales/{material}/restaurar', [MaterialController::class, 'restaurar']);
    });

    // La "Facturación" vieja (GET /facturacion/ordenes, FacturacionController) se
    // quitó el 2026-11-14: la reemplaza Facturación electrónica (usuario).

    // Facturación electrónica con Alegra (docs/PROYECTO.md §6.4). El
    // permiso (facturador o supervisor, también para Ajustes) se revisa en el
    // controlador. Rutas literales antes de las de {id}.
    Route::prefix('facturacion-electronica')->controller(\App\Http\Controllers\FacturacionElectronicaController::class)->group(function () {
        Route::get('/estado',              'estado');
        Route::get('/pendientes',          'pendientes');
        Route::get('/facturas',            'facturas');
        Route::get('/reglas',              'reglas');
        Route::put('/reglas',              'guardarReglas');
        Route::get('/alegra/catalogos',    'catalogos');
        Route::get('/alegra/items',        'itemsAlegra');
        Route::get('/alegra/contactos',    'contactosAlegra');
        Route::put('/clientes/{id}',       'guardarCliente')->whereNumber('id');
        Route::put('/productos/{id}/alegra', 'emparejarProducto')->whereNumber('id');
        Route::get('/ordenes/{id}',        'detalle')->whereNumber('id');
        Route::post('/ordenes/{id}/facturar', 'facturar')->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/ordenes/{id}/externa',  'registrarExterna')->whereNumber('id');
        Route::post('/facturas/{id}/actualizar',          'actualizar')->whereNumber('id');
        Route::post('/facturas/{id}/registrar-pagos',     'registrarPagos')->whereNumber('id');
        Route::post('/facturas/{id}/diferencia-resuelta', 'diferenciaResuelta')->whereNumber('id');
        Route::get('/facturas/{id}/nota-credito', 'notaCreditoPropuesta')->whereNumber('id');
        Route::post('/facturas/{id}/nota-credito', 'hacerNotaCredito')->whereNumber('id');
    });

    // Agente de IA
    Route::post('/agent/chat',           [AgentController::class,   'chat'])->middleware('throttle:30,1');
    Route::post('/calcular-precio-item', [PrecioItemController::class, 'calcular'])->middleware('throttle:20,1');

    // Consultas de costo (cotizaciones para productos personalizados)
    Route::get('/consultas-costo/receptores',                    [ConsultaCostoController::class, 'receptores']);
    Route::get('/consultas-costo',                               [ConsultaCostoController::class, 'index']);
    // Solo el número de pendientes, para el menú.
    Route::get('/consultas-costo/conteo',                        [ConsultaCostoController::class, 'conteo']);
    // Pedir un precio es el módulo Consultar costo; responder sigue con las
    // reglas del controlador (quien tiene Costos).
    Route::post('/consultas-costo',                              [ConsultaCostoController::class, 'store'])->middleware('permiso:acceso_consultas_costo');
    Route::get('/consultas-costo/{id}',                          [ConsultaCostoController::class, 'show'])->whereNumber('id');
    Route::put('/consultas-costo/{id}/items/{itemId}',           [ConsultaCostoController::class, 'guardarItem'])->whereNumber('id')->whereNumber('itemId');
    Route::post('/consultas-costo/{id}/items/{itemId}/receta',   [ConsultaCostoController::class, 'crearReceta'])->whereNumber('id')->whereNumber('itemId');
    Route::post('/consultas-costo/{id}/enviar',                  [ConsultaCostoController::class, 'enviar'])->whereNumber('id');
    Route::patch('/consultas-costo/{id}/ajustar-precio',         [ConsultaCostoController::class, 'ajustarPrecio'])->whereNumber('id');
    Route::get('/consultas-costo/{id}/mensajes',                 [ConsultaCostoController::class, 'mensajes'])->whereNumber('id');
    Route::post('/consultas-costo/{id}/mensajes',                [ConsultaCostoController::class, 'enviarMensaje'])->whereNumber('id');

    // Configuración de costos — el ebanista sigue automático; el resto
    // (incluido el supervisor) necesita acceso_costos.
    Route::middleware('permiso:acceso_costos,ebanista')->group(function () {
        Route::get('/configuracion/costos',                      [ConfiguracionCostosController::class, 'index']);
        Route::put('/configuracion/costos',                      [ConfiguracionCostosController::class, 'guardar']);
        Route::put('/configuracion/costos/factor-venta',         [ConfiguracionCostosController::class, 'guardarFactorVenta']);
        // Desperdicio e indirectos generales: recalcula todas las recetas
        Route::put('/configuracion/costos/extras',               [ConfiguracionCostosController::class, 'guardarExtras']);
        // Reglas del negocio para el cotizador de IA (Fase 5: cada empresa las suyas)
        Route::put('/configuracion/costos/reglas-cotizador',     [ConfiguracionCostosController::class, 'guardarReglasCotizador']);
        // Simulador: "si la espuma sube 10 %, ¿qué pasa con mis costos y márgenes?" (solo lee)
        Route::post('/costos/simular',                           [\App\Http\Controllers\SimuladorCostosController::class, 'simular']);
        // Margen de lo vendido, con el costo congelado el día de la venta
        Route::get('/costos/margen-ventas',                      [\App\Http\Controllers\SimuladorCostosController::class, 'margenVentas']);
        Route::post('/configuracion/costos/cargos',              [ConfiguracionCostosController::class, 'crearCargo']);
        Route::delete('/configuracion/costos/cargos/{cargo}',    [ConfiguracionCostosController::class, 'eliminarCargo']);
        Route::post('/configuracion/costos/procesos',            [ConfiguracionCostosController::class, 'crearProceso']);
        Route::delete('/configuracion/costos/procesos/{id}',     [ConfiguracionCostosController::class, 'eliminarProceso']);

        
        // Mano de obra sin costo fijo: el tipo se escoge en la ficha y el costo se escribe ahí
        Route::get('/costos/tipos-mano-obra',                    [\App\Http\Controllers\TipoManoObraController::class, 'index']);
        Route::post('/costos/tipos-mano-obra',                   [\App\Http\Controllers\TipoManoObraController::class, 'store']);
        Route::patch('/costos/tipos-mano-obra/{id}',             [\App\Http\Controllers\TipoManoObraController::class, 'update'])->whereNumber('id');
        Route::delete('/costos/tipos-mano-obra/{id}',            [\App\Http\Controllers\TipoManoObraController::class, 'destroy'])->whereNumber('id');
        Route::get('/cotizador/precision',                       [PrecisionCotizadorController::class, 'index']);
    });

    // Comisiones
    Route::prefix('comisiones')->group(function () {
        Route::get('/',                          [ComisionController::class, 'index']);
        Route::get('/vendedores',                [ComisionController::class, 'vendedores']);
        Route::get('/resumen',                   [ComisionController::class, 'resumen']);
        Route::get('/metas',                     [ComisionController::class, 'getMetas']);
        // Los independientes cobran por porcentaje fijo, no por meta
        Route::get('/independientes',            [ComisionController::class, 'independientes']);
        Route::get('/asesores-asignados',        [ComisionController::class, 'getAsesoresAsignados']);
        // Pagar, metas, equipos, anticipos…: el supervisor, o quien tiene "También las paga".
        Route::post('/metas',                    [ComisionController::class, 'setMeta'])->middleware('permiso:paga_comisiones');
        Route::post('/recalcular',               [ComisionController::class, 'recalcular'])->middleware('permiso:paga_comisiones');
        // Recalcular corre aparte (tardaba minutos): la pantalla pregunta cómo va.
        Route::get('/recalcular/estado',         [ComisionController::class, 'estadoRecalcular']);
        Route::post('/asesores-asignados',       [ComisionController::class, 'addAsesor'])->middleware('permiso:paga_comisiones');
        // Si en esa tienda la comision es del equipo o de cada quien.
        Route::patch('/tiendas/{id}/compartidas', [ComisionController::class, 'setComisionesCompartidas'])
            ->middleware('permiso:paga_comisiones')->whereNumber('id');
        // Si liquida el pool cada mes o cada trimestre: guardado en la tienda.
        Route::patch('/tiendas/{id}/periodicidad', [ComisionController::class, 'setPeriodicidad'])
            ->middleware('permiso:paga_comisiones')->whereNumber('id');
        // Quién cambió qué: metas, equipos, reemplazos, pagos.
        Route::get('/bitacora',                  [ComisionController::class, 'bitacora']);
        // Reglas del cálculo con fecha (porcentajes, día de pago, 50 %…): las
        // ve quien tiene Comisiones, las cambia quien tiene "Reglas de comisión".
        Route::get('/reglas',                    [ReglaComisionController::class, 'index']);
        // Lo que rige en un mes, para los textos de Ayuda, desglose y Excel.
        Route::get('/reglas/vigentes',           [ReglaComisionController::class, 'vigentes']);
        Route::post('/reglas',                   [ReglaComisionController::class, 'guardar'])->middleware('role:supervisor');
        Route::post('/reglas/simular',           [ReglaComisionController::class, 'simular'])->middleware('role:supervisor');
        Route::delete('/reglas/{id}',            [ReglaComisionController::class, 'quitar'])->middleware('role:supervisor')->whereNumber('id');
        // Anticipos de comisión: lo que se llevan cada mes y se les descuenta al pagar.
        Route::get('/anticipos',                 [ComisionController::class, 'anticipos']);
        Route::post('/anticipos',                [ComisionController::class, 'setAnticipo'])->middleware('permiso:paga_comisiones');
        Route::put('/anticipos/mes',             [ComisionController::class, 'setAnticipoDelMes'])->middleware('permiso:paga_comisiones');
        // Una orden que no suma a la meta ni al pool y no paga comisión (con motivo).
        Route::patch('/ordenes/{id}/fuera-del-pool', [ComisionController::class, 'fueraDelPool'])->middleware('permiso:paga_comisiones')->whereNumber('id');
        // Abono: una parte de una comisión ya lista que se dio antes de pagarla toda.
        Route::post('/abonos',                   [ComisionController::class, 'registrarAbono'])->middleware('permiso:paga_comisiones');
        Route::delete('/abonos/{id}',            [ComisionController::class, 'quitarAbono'])->middleware('permiso:paga_comisiones')->whereNumber('id');
        Route::delete('/asesores-asignados/{id}',[ComisionController::class, 'removeAsesor'])->middleware('permiso:paga_comisiones')->whereNumber('id');
        // Quién fue a cubrir a otra tienda y por cuántos días: es lo que
        // reparte el pool cuando alguien reemplaza.
        Route::get('/reemplazos',                [ComisionController::class, 'getReemplazos']);
        Route::post('/reemplazos',               [ComisionController::class, 'addReemplazo'])->middleware('permiso:paga_comisiones');
        Route::put('/reemplazos/{id}',           [ComisionController::class, 'editReemplazo'])->middleware('permiso:paga_comisiones')->whereNumber('id');
        Route::delete('/reemplazos/{id}',        [ComisionController::class, 'removeReemplazo'])->middleware('permiso:paga_comisiones')->whereNumber('id');
        Route::post('/pagar-listas',             [ComisionController::class, 'pagarListas'])->middleware('permiso:paga_comisiones');
        // Todo lo que hay por pagar, un bloque por mes (los meses que se juntan
        // por pagar tarde), y pagar varios meses del más viejo al más nuevo.
        Route::get('/por-pagar',                 [ComisionController::class, 'porPagar']);
        // El Excel de una tienda en un mes, para mandárselo a sus vendedores.
        // El Excel "Pagos pendientes": lo que toca, lo que ya se dio y lo que falta.
        Route::get('/pagos-pendientes/quienes',  [ComisionController::class, 'quienesTienenPendientes']);
        Route::get('/pagos-pendientes',          [ComisionController::class, 'pagosPendientes']);
        Route::get('/libro-tienda',              [ComisionController::class, 'libroTienda']);
        // El comprobante para imprimir y firmar: lo que se va a pagar o lo ya pagado.
        Route::get('/comprobante',               [ComisionController::class, 'comprobante']);
        Route::post('/pagar-meses',              [ComisionController::class, 'pagarMeses'])->middleware('permiso:paga_comisiones');
        Route::post('/{id}/pagar',               [ComisionController::class, 'marcarPagada'])->middleware('permiso:paga_comisiones')->whereNumber('id');
        // Un pago marcado por error se puede deshacer (queda en la bitácora).
        Route::post('/{id}/deshacer-pago',       [ComisionController::class, 'deshacerPago'])->middleware('permiso:paga_comisiones')->whereNumber('id');
    });

    // Redes (módulo WhatsApp centralizado)
    // Con el permiso de Redes, como la pantalla. Antes cualquier sesión (un
    // conductor) veía todas las conversaciones con el teléfono del cliente y
    // podía tomarlas, lo que silencia a Elena (revisión de seguridad, 2026-11-14).
    Route::get('/redes/conversaciones',                       [RedesController::class, 'index'])->middleware('permiso:acceso_redes,supervisor');
    Route::post('/redes/conversaciones/{id}/tomar',           [RedesController::class, 'tomar'])->middleware('permiso:acceso_redes,supervisor');
    Route::post('/redes/conversaciones/{id}/terminar',        [RedesController::class, 'terminar'])->middleware('permiso:acceso_redes,supervisor');
    Route::delete('/redes/conversaciones/terminadas',         [RedesController::class, 'limpiarTerminadas'])->middleware('role:supervisor');
    // Métricas no es un módulo aparte: va junto con Redes.
    Route::get('/redes/metricas',                             [RedesController::class, 'metricas'])->middleware('permiso:acceso_redes');
    Route::get('/redes/catalogos',                            [RedesController::class, 'catalogos']);

    // Citas
    Route::get('/citas',          [CitaController::class, 'index']);
    Route::post('/citas',         [CitaController::class, 'store']);
    Route::patch('/citas/{id}',   [CitaController::class, 'update']);

    // Visitas y tareas asignadas a otra persona (Citas → Visitas). Las literales antes que {id}.
    Route::get('/visitas',                     [VisitaController::class, 'index']);
    Route::get('/visitas/pendientes/cuantas',  [VisitaController::class, 'cuantasPendientes']);
    Route::get('/visitas/personas',            [VisitaController::class, 'personas']);
    Route::post('/visitas',                    [VisitaController::class, 'store']);
    Route::patch('/visitas/{id}',              [VisitaController::class, 'update'])->whereNumber('id');
    Route::post('/visitas/{id}/cerrar',        [VisitaController::class, 'cerrar'])->whereNumber('id');
    Route::post('/visitas/{id}/cancelar',      [VisitaController::class, 'cancelar'])->whereNumber('id');

    // Caja de tienda
    // Módulo Caja (ModulosDeVenta).
    // Lo que trae quien cobró en efectivo al entregar (solo lo suyo; con la caja del conductor prendida).
    Route::get('/mi-efectivo-de-entregas', [CajaController::class, 'miEfectivoDeEntregas']);
    Route::prefix('caja')->middleware('permiso:acceso_caja')->group(function () {
        Route::get('/balance',     [CajaController::class, 'balance']);
        Route::get('/movimientos', [CajaController::class, 'movimientos']);
        Route::post('/movimiento', [CajaController::class, 'registrarMovimiento']);
        // Cierre diario con arqueo (2026-12-22): abrir con base, cerrar contando.
        Route::get('/sesion',      [CajaController::class, 'sesion']);
        Route::post('/abrir',      [CajaController::class, 'abrir']);
        Route::post('/cerrar',     [CajaController::class, 'cerrar']);
        Route::get('/cierres',     [CajaController::class, 'cierres']);
        // Caja del conductor, apagada de fábrica (Gestión → Ajustes).
        Route::get('/efectivo-de-entregas', [CajaController::class, 'efectivoDeEntregas']);
        Route::post('/recibir-efectivo',    [CajaController::class, 'recibirEfectivoDeEntregas']);
        Route::middleware('role:supervisor')->group(function () {
            Route::get('/resumen-tiendas',        [CajaController::class, 'resumenTiendas']);
            Route::delete('/movimiento/{id}',     [CajaController::class, 'eliminarMovimiento'])->whereNumber('id');
        });
    });

    // Fichas Técnicas (costos de producción). Ya no hay "reimportar" por HTTP:
    // borraba todas las fichas y las recargaba desde una carpeta local que en
    // el servidor no existe. Queda solo como `php artisan fichas:importar`.
    Route::middleware('permiso:acceso_costos,ebanista')->group(function () {
        Route::get('/fichas-tecnicas',                           [FichaTecnicaController::class, 'index']);
        Route::get('/fichas-tecnicas/materiales-sugeridos',      [FichaTecnicaController::class, 'materialesSugeridos']);
        // Los productos de Inventario con su receta (o en espera) y las fichas sueltas
        Route::get('/fichas-tecnicas/productos',                 [FichaTecnicaController::class, 'productos']);
        // Importado o comprado hecho: no se le calcula costo de fabricación
        Route::put('/fichas-tecnicas/productos/{producto}/origen', [FichaTecnicaController::class, 'origenProducto'])->whereNumber('producto');
        Route::get('/fichas-tecnicas/{fichaTecnica}',            [FichaTecnicaController::class, 'show']);
        // Cómo ha cambiado el costo de la receta (cuándo, cuánto, por qué y quién)
        Route::get('/fichas-tecnicas/{fichaTecnica}/historial',  [FichaTecnicaController::class, 'historial']);
        Route::post('/fichas-tecnicas',                          [FichaTecnicaController::class, 'store']);
        Route::patch('/fichas-tecnicas/{fichaTecnica}/items',    [FichaTecnicaController::class, 'updateItems']);
        Route::post('/fichas-tecnicas/{fichaTecnica}/duplicar',  [FichaTecnicaController::class, 'duplicar']);
        // Al revés: la receta hecha en Costos crea su producto en Inventario (con precio de venta,
        // categoría, foto, tiendas y medidas). Pide además poder editar el catálogo.
        Route::post('/fichas-tecnicas/{fichaTecnica}/a-inventario', [FichaTecnicaController::class, 'aInventario']);
        Route::patch('/fichas-tecnicas/{fichaTecnica}/producto', [FichaTecnicaController::class, 'vincularProducto']);
    });
    // Borrar una ficha le quita una referencia al cotizador: igual que borrar materiales
    Route::middleware(['role:supervisor', 'permiso:acceso_costos'])->group(function () {
        // Borrar = archivar; desde "Archivadas" se devuelve
        Route::delete('/fichas-tecnicas/{fichaTecnica}',         [FichaTecnicaController::class, 'destroy']);
        Route::post('/fichas-tecnicas/{fichaTecnica}/restaurar', [FichaTecnicaController::class, 'restaurar']);
    });
});
