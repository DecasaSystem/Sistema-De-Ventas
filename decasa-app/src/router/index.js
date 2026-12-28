import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useModulosStore } from '@/stores/modulos'
import { useToast } from '@/composables/useToast'

/**
 * Quién entra a un módulo creado a partir de otro: el mismo que entra al
 * original. Espumas nació de Telas, así que lo abre quien usa o recarga telas.
 */
export const ENTRA_A_PLANTILLA = {
  telas: auth => auth.puedeUsarTelas || auth.puedeRecargarTelas,
}

const routes = [
  { path: '/login', name: 'login', component: () => import('@/views/LoginView.vue'), meta: { guest: true } },
  // Olvidé mi contraseña: pedir el enlace, y donde se crea la nueva (llega al correo).
  { path: '/olvide-clave', name: 'olvide-clave', component: () => import('@/views/OlvideClaveView.vue'), meta: { guest: true } },
  { path: '/nueva-clave', name: 'nueva-clave', component: () => import('@/views/NuevaClaveView.vue') },
  // Catálogo público: el link que se le manda a un cliente. Sin `requiresAuth`
  // ni `guest`, porque lo abre cualquiera —tenga o no sesión abierta—.
  { path: '/catalogo/:seccion', name: 'catalogo-publico', component: () => import('@/views/CatalogoPublicoView.vue') },
  // Catálogos visuales públicos: la portada con todas las categorías y el
  // visor tipo revista de cada una. También sin sesión.
  // Donde el cliente lee y firma el anexo de garantías (el enlace que le
  // llega por WhatsApp o correo). Sin sesión: la llave es el token.
  { path: '/firmar/:token', name: 'firmar-anexo', component: () => import('@/views/FirmarAnexoView.vue') },
  // La invitación que le llega a un trabajador para entrar con su correo real.
  { path: '/invitacion/:llave', name: 'invitacion', component: () => import('@/views/InvitacionView.vue') },
  // Qué es el programa y qué hace con los datos: las pide Google para dejar entrar con sus cuentas.
  { path: '/sodege', name: 'que-es-sodege', component: () => import('@/views/QueEsSodegeView.vue') },
  { path: '/privacidad', name: 'privacidad', component: () => import('@/views/PrivacidadView.vue') },
  { path: '/c', name: 'catalogos-portada', component: () => import('@/views/CatalogosPortadaView.vue') },
  { path: '/c/:slug', name: 'catalogo-visor', component: () => import('@/views/CatalogoVisorView.vue') },
  { path: '/',        name: 'dashboard',  component: () => import('@/views/DashboardView.vue'),  meta: { requiresAuth: true } },
  { path: '/ordenes', name: 'ordenes',    component: () => import('@/views/OrdenesView.vue'),    meta: { requiresAuth: true, restauraSolo: true, requiresOrdenes: true } },
  { path: '/ordenes/:id', name: 'orden-detalle', component: () => import('@/views/OrdenDetalleView.vue'), meta: { requiresAuth: true } },
  { path: '/ordenes/nueva', name: 'nueva-orden', component: () => import('@/views/NuevaOrdenView.vue'), meta: { requiresAuth: true, requiresNuevaOrden: true } },
  // Historial de las que borró un supervisor.
  { path: '/ordenes/eliminadas', name: 'ordenes-eliminadas', component: () => import('@/views/OrdenesEliminadasView.vue'), meta: { requiresAuth: true, requiresSupervisor: true } },
  { path: '/clientes', name: 'clientes',  component: () => import('@/views/ClientesView.vue'),   meta: { requiresAuth: true, requiresClientes: true } },
  { path: '/clientes/:id', name: 'cliente-detalle', component: () => import('@/views/ClienteDetalleView.vue'), meta: { requiresAuth: true, requiresClientes: true } },
  { path: '/inventario', name: 'inventario', component: () => import('@/views/InventarioView.vue'), meta: { requiresAuth: true, requiresInventario: true } },
  { path: '/produccion', name: 'produccion', component: () => import('@/views/ProduccionView.vue'), meta: { requiresAuth: true, requiresProduccion: true } },
  // Cuánto trabajo hay: supervisor o quien ve producción (el backend lo vuelve a mirar).
  { path: '/carga-trabajo', name: 'carga-trabajo', component: () => import('@/views/CargaTrabajoView.vue'), meta: { requiresAuth: true, requiresCargaTrabajo: true } },
  { path: '/carga-trabajo/ayuda', name: 'carga-trabajo-ayuda', component: () => import('@/views/AyudaCargaTrabajoView.vue'), meta: { requiresAuth: true, requiresCargaTrabajo: true } },
  { path: '/mis-stats',  name: 'mis-stats',  component: () => import('@/views/StatsVendedorView.vue'), meta: { requiresAuth: true, requiresEstadisticas: true } },
  { path: '/mis-stats-conductor', name: 'mis-stats-conductor', component: () => import('@/views/StatsConductorView.vue'), meta: { requiresAuth: true, requiresConductor: true } },
  { path: '/reportes',   name: 'reportes',   component: () => import('@/views/ReportesView.vue'),   meta: { requiresAuth: true, requiresReportes: true } },
  { path: '/usuarios', name: 'usuarios', component: () => import('@/views/UsuariosView.vue'), meta: { requiresAuth: true, requiresSupervisor: true } },
  { path: '/gestion', name: 'gestion', component: () => import('@/views/GestionView.vue'), meta: { requiresAuth: true, requiresSupervisor: true } },
  { path: '/nomina', name: 'nomina', component: () => import('@/views/NominaView.vue'), meta: { requiresAuth: true, requiresNomina: true } },
  { path: '/finanzas', name: 'finanzas', component: () => import('@/views/FinanzasView.vue'), meta: { requiresAuth: true, requiresFinanzas: true } },
  { path: '/usuarios/crear', name: 'usuario-crear', component: () => import('@/views/UsuarioCrearView.vue'), meta: { requiresAuth: true, requiresSupervisor: true } },
  { path: '/usuarios/:id', name: 'usuario-detalle', component: () => import('@/views/UsuarioDetalleView.vue'), meta: { requiresAuth: true, requiresSupervisor: true } },
  { path: '/perfil', name: 'perfil', component: () => import('@/views/PerfilView.vue'), meta: { requiresAuth: true } },
  { path: '/despacho', name: 'despacho', component: () => import('@/views/DespachoView.vue'), meta: { requiresAuth: true, requiresDespacho: true } },
  { path: '/mis-entregas', name: 'mis-entregas', component: () => import('@/views/MisEntregasView.vue'), meta: { requiresAuth: true, requiresConductor: true } },
  { path: '/surtir', name: 'surtir', component: () => import('@/views/SurtirView.vue'), meta: { requiresAuth: true, requiresSurtir: true } },
  // Nuevas rutas para roles de producción
  { path: '/mis-pasos', name: 'mis-pasos', component: () => import('@/views/EbanistaView.vue'), meta: { requiresAuth: true, requiresProduccionWorker: true } },
  { path: '/stats/vendedor/:id', name: 'stats-vendedor', component: () => import('@/views/StatsVendedorDetalleView.vue'), meta: { requiresAuth: true, requiresReportes: true } },
  { path: '/costos', name: 'costos', component: () => import('@/views/CostosView.vue'), meta: { requiresAuth: true, requiresCostos: true } },
  // La "Facturación" vieja se quitó el 2026-11-14 (la reemplaza Facturación
  // electrónica): un enlace o acceso guardado a /facturacion llega a la nueva.
  { path: '/facturacion', redirect: { name: 'facturacion-electronica' } },
  // Facturación electrónica con Alegra: lista, revisión de cada orden y Ajustes.
  { path: '/facturacion-electronica', name: 'facturacion-electronica', component: () => import('@/views/FacturacionElectronicaView.vue'), meta: { requiresAuth: true, requiresFacturaElectronica: true } },
  { path: '/facturacion-electronica/ordenes/:id', name: 'factura-orden', component: () => import('@/views/FacturaOrdenView.vue'), meta: { requiresAuth: true, requiresFacturaElectronica: true } },
  { path: '/reserva', name: 'reserva', component: () => import('@/views/ReservaView.vue'), meta: { requiresAuth: true, requiresReserva: true } },
  { path: '/redes',       name: 'redes',       component: () => import('@/views/RedesView.vue'),       meta: { requiresAuth: true, requiresRedes: true } },
  // Métricas no es un módulo aparte: va junto con Redes.
  { path: '/redes/metricas', name: 'metricas-redes', component: () => import('@/views/MetricasRedesView.vue'), meta: { requiresAuth: true, requiresRedes: true } },
  { path: '/comisiones',  name: 'comisiones',  component: () => import('@/views/ComisionesView.vue'),  meta: { requiresAuth: true, requiresComisiones: true } },
  // Cómo funcionan las comisiones: solo reglas y ejemplos, sin plata de nadie,
  // así que la puede leer cualquiera (los vendedores también la necesitan).
  { path: '/comisiones/ayuda', name: 'comisiones-ayuda', component: () => import('@/views/AyudaComisionesView.vue'), meta: { requiresAuth: true } },
  // Las reglas del cálculo (porcentajes, día de pago, 50 %…): las ve quien
  // tiene Comisiones; cambiarlas pide el permiso "Reglas de comisión".
  { path: '/comisiones/reglas', name: 'comisiones-reglas', component: () => import('@/views/ReglasComisionView.vue'), meta: { requiresAuth: true, requiresComisiones: true } },
  { path: '/citas',  name: 'citas',  component: () => import('@/views/CitasView.vue'),  meta: { requiresAuth: true } },
  { path: '/cotizaciones',     name: 'cotizaciones',       component: () => import('@/views/CotizacionesView.vue'),      meta: { requiresAuth: true, requiresCotizaciones: true } },
  { path: '/cotizaciones/:id', name: 'cotizacion-detalle', component: () => import('@/views/CotizacionDetalleView.vue'), meta: { requiresAuth: true, requiresCotizaciones: true } },
  { path: '/consultas-costo', name: 'consultas', component: () => import('@/views/ConsultasView.vue'), meta: { requiresAuth: true, requiresConsultas: true } },
  { path: '/consultas-costo/:id', name: 'consulta-detalle', component: () => import('@/views/ConsultaDetalleView.vue'), meta: { requiresAuth: true, requiresConsultas: true } },
  { path: '/telas', name: 'telas', component: () => import('@/views/TelasView.vue'), meta: { requiresAuth: true, requiresTelas: true } },
  // Un módulo que la empresa creó a partir de otro (Espumas a partir de
  // Telas). La clave dice cuál es; la pantalla y el permiso son los de la
  // plantilla de la que nació.
  { path: '/m/:clave', name: 'modulo', component: () => import('@/views/ModuloView.vue'), props: true, meta: { requiresAuth: true, requiresModulo: true } },
  { path: '/caja',  name: 'caja',  component: () => import('@/views/CajaView.vue'),  meta: { requiresAuth: true, requiresCaja: true } },
  // Solo accesible desde el botón en el Home, a propósito: no va en el nav inferior.
  { path: '/proveedores', name: 'proveedores', component: () => import('@/views/ProveedoresView.vue'), meta: { requiresAuth: true } },
  { path: '/compras', name: 'compras', component: () => import('@/views/ComprasView.vue'), meta: { requiresAuth: true, requiresCompras: true } },
  // Encargos: la lista completa es de quien administra el módulo; la ficha de
  // una persona la abre también ella misma (el backend no deja ver la ajena).
  { path: '/encargos', name: 'encargos', component: () => import('@/views/EncargosView.vue'), meta: { requiresAuth: true, requiresEncargos: true } },
  { path: '/encargos/:id', name: 'encargo-trabajador', component: () => import('@/views/EncargoTrabajadorView.vue'), meta: { requiresAuth: true, requiresEncargos: true } },
]

/**
 * Si se llegó a esta pantalla con "atrás" (o adelante), y desde cuál.
 *
 * Las listas lo usan para saber si tienen que restaurar donde iba el usuario o
 * empezar de cero. Se anota en `afterEach`, que corre ANTES de montar la
 * pantalla: `scrollBehavior` corre después, y ahí la lista ya habría pintado
 * vacía.
 */
let _atras = false
let _volviendo = false
let _llegoDe = null
export const seVolvioAtras = () => _volviendo
export const pantallaAnterior = () => _llegoDe

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
  scrollBehavior(to, from, savedPosition) {
    // Las listas que cargan por scroll se restauran solas: al volver todavía
    // no existe el contenido que había, así que el navegador no tiene a dónde
    // ir y terminaría dejándote al final de la primera página.
    if (to.meta.restauraSolo) return false

    if (! savedPosition) return { top: 0 }

    // Se espera un instante antes de devolver la altura: casi todas las
    // pantallas piden sus datos al montarse, y si se salta de inmediato el
    // contenido todavía no existe, así que el navegador no tiene hasta dónde
    // bajar y te deja arriba igual.
    return new Promise((resolve) => {
      setTimeout(() => resolve(savedPosition), 120)
    })
  },
})

router.options.history.listen((_a, _de, info) => { _atras = info.type === 'pop' })
router.afterEach((_a, de, fallo) => {
  if (! fallo) {
    _volviendo = _atras
    _llegoDe   = de.name ?? null
  }
  _atras = false
})

// Cuando un chunk lazy falla por cache stale (deployment nuevo), navegar directamente.
// Una sola vez por pantalla: si al recargar vuelve a fallar (navegador viejo que no
// entiende el archivo, antivirus o red que lo bloquea), recargar otra vez no lo
// arregla y la página se quedaba recargando en bucle ("se queda cargando rapidito"
// en el PC de otra persona y en el mío no). Ahí se para y se dice qué pasa.
const LLAVE_RECARGA = 'recarga-por-chunk'
router.onError((err, to) => {
  const isChunkError = err?.message && (
    err.message.includes('Failed to fetch dynamically imported module') ||
    err.message.includes('Importing a module script failed') ||
    err.message.includes('error loading dynamically imported module') ||
    err.message.includes('MIME type')
  )
  if (!isChunkError) return
  const destino = to?.fullPath ?? window.location.pathname
  let anterior = null
  try { anterior = JSON.parse(sessionStorage.getItem(LLAVE_RECARGA) ?? 'null') } catch { /* sin almacenamiento */ }
  if (anterior?.ruta === destino && Date.now() - anterior.en < 60_000) {
    console.error('[router] La pantalla no carga ni recargando:', err)
    useToast().error('Esta pantalla no cargó. Actualiza el navegador (Chrome o Edge al día) o borra los datos del sitio e intenta de nuevo.', 15000)
    return
  }
  try { sessionStorage.setItem(LLAVE_RECARGA, JSON.stringify({ ruta: destino, en: Date.now() })) } catch { /* sin almacenamiento */ }
  window.location.href = destino
})

router.beforeEach((to) => {
  const auth = useAuthStore()

  if (to.meta.requiresAuth && !auth.isAuthenticated) return { name: 'login' }
  if (to.meta.guest && auth.isAuthenticated) return { name: 'dashboard' }
  if (!puedeAbrir(to, auth)) return { name: 'dashboard' }
  // Módulo apagado en Gestión → Módulos: tampoco se abre con un enlace o un
  // aviso viejo (usuario, 2026-12-14: "que se apague de verdad").
  const modulo = moduloDeLaRuta(to)
  if (modulo && !useModulosStore().visible(modulo)) return { name: 'dashboard' }
})

/**
 * De qué módulo de Gestión es esta pantalla, o null si no se apaga nunca.
 * Casi todas se llaman igual que su módulo; las de adentro (detalle, ayuda)
 * van con el de su lista. Inicio, Gestión, Perfil y el detalle de una orden no
 * se apagan: son de donde se enciende lo demás o lo que siempre se necesita.
 */
const MODULO_DE_PANTALLA = {
  'comisiones-ayuda': 'comisiones', 'comisiones-reglas': 'comisiones',
  'cotizacion-detalle': 'cotizaciones', 'consulta-detalle': 'consultas',
  'encargo-trabajador': 'encargos', 'cliente-detalle': 'clientes',
  'facturacion-electronica': 'facturacion', 'factura-orden': 'facturacion',
  'carga-trabajo-ayuda': 'carga-trabajo',
}
const NUNCA_SE_APAGAN = new Set(['dashboard', 'gestion', 'perfil', 'login', 'orden-detalle'])
export function moduloDeLaRuta(to) {
  const nombre = typeof to.name === 'string' ? to.name : null
  if (!nombre || NUNCA_SE_APAGAN.has(nombre) || !to.meta?.requiresAuth) return null
  return MODULO_DE_PANTALLA[nombre] ?? nombre
}

/**
 * Si esta persona puede abrir la pantalla, según los permisos de la ruta.
 * Es la regla del guard de arriba; la usa también la barra de abajo
 * (App.vue) para ofrecer solo módulos que de verdad se pueden abrir.
 * `to` es la ruta que llega al guard o una resuelta con router.resolve.
 */
export function puedeAbrir(to, auth) {
  if (to.meta.requiresSupervisor && !auth.isSupervisor) return false
  if (to.meta.requiresReportes && !auth.puedeReportes) return false
  // Surtir y Traslado comparten pantalla (fase 7): entra quien tenga cualquiera.
  if (to.meta.requiresSurtir && !auth.puedeSurtir && !auth.puedeTrasladar) return false
  if (to.meta.requiresCostos && !auth.puedeCostos) return false
  if (to.meta.requiresConductor && auth.usuario?.rol !== 'conductor') return false
  if (to.meta.requiresProduccionWorker && !auth.tieneAccesoPasos) return false
  if (to.meta.requiresFacturador && !auth.isFacturador) return false
  if (to.meta.requiresFacturaElectronica && !auth.puedeFacturarElectronica) return false
  if (to.meta.requiresRedes       && !auth.tieneAccesoRedes)       return false
  if (to.meta.requiresComisiones  && !auth.tieneAccesoComisiones)  return false
  if (to.meta.requiresDespacho    && !auth.puedeDespacho)          return false
  if (to.meta.requiresNomina      && !auth.puedeNomina)            return false
  if (to.meta.requiresFinanzas    && !auth.puedeFinanzas)          return false
  if (to.meta.requiresCompras     && !auth.puedeCompras)           return false
  // Entra quien administra el módulo y también quien solo responde por lo
  // suyo: ver de qué respondes tú no es administrar nada.
  if (to.meta.requiresEncargos    && !auth.puedeEncargos && !auth.llevaEncargos) return false
  // El vendedor sigue entrando (ve solo lo suyo); el supervisor necesita el
  // permiso para el tablero completo del taller.
  // Producción se activa por trabajador, sea cual sea su cargo. El vendedor
  // entra igual: ahí ve sus propios pedidos.
  if (to.meta.requiresProduccion && !(auth.usuario?.rol === 'vendedor' || auth.puedeProduccion)) return false
  if (to.meta.requiresCargaTrabajo && !(auth.isSupervisor || auth.puedeProduccion)) return false
  // Vender como módulos: cada pantalla con su interruptor (ModulosDeVenta).
  if (to.meta.requiresNuevaOrden   && !auth.puedeNuevaOrden)   return false
  if (to.meta.requiresOrdenes      && !auth.puedeOrdenes)      return false
  if (to.meta.requiresClientes     && !auth.puedeClientes)     return false
  if (to.meta.requiresCotizaciones && !auth.puedeCotizaciones) return false
  if (to.meta.requiresEstadisticas && !auth.puedeEstadisticas) return false
  // Consultar costo: quien pide (el módulo) o quien responde (Costos).
  if (to.meta.requiresConsultas && !auth.puedeConsultarCosto && !auth.puedeCostos) return false
  if (to.meta.requiresInventario && !auth.puedeInventario) return false
  // Prefabricados (pestaña de Reserva) lo ve también quien tiene Producción (2026-12-11).
  if (to.meta.requiresReserva && !(auth.puedeReserva || auth.isSupervisor || auth.puedeProduccion)) return false
  if (to.meta.requiresTelas && !auth.puedeUsarTelas && !auth.puedeRecargarTelas) return false
  // Si la lista de módulos todavía no llegó (se abrió el enlace directo), se
  // deja pasar: la pantalla la pide y decide ella si existe y si se puede.
  if (to.meta.requiresModulo) {
    const plantilla = useModulosStore().plantilla(to.params.clave)
    const entra = plantilla && ENTRA_A_PLANTILLA[plantilla]
    if (entra && !entra(auth)) return false
  }
  if (to.meta.requiresCaja && !auth.puedeCaja) return false
  return true
}

export default router
