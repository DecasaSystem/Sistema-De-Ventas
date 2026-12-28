/**
 * Registro de errores de la app: lo que falla en el celular llega al servidor.
 *
 * El 2026-11-30 el usuario contó que en el PWA del celular le salían errores
 * que en el computador no (al asignar fechas de entrega y en otros sitios que
 * no recordaba). No había forma de saber cuáles: el celular no deja ver la
 * consola y los mensajes de la pantalla son genéricos ("Error al guardar…").
 *
 * Aquí se juntan los errores de JavaScript, las pantallas que no cargan y las
 * peticiones que fallan por red, timeout, 5xx, 401, 403 o 429 (un 422 es una
 * validación normal y no se manda). Cada uno va con lo que sirve para
 * entenderlo: versión de la app, si está instalada, si había red, cuánto
 * llevaba abierta y cuánto hacía que volvió de segundo plano. Nada de tokens,
 * ni de lo que se escribió, ni la parte "?…" de la dirección.
 *
 * Se guardan en el aparato (para no perderlos si no hay red) y se mandan en
 * tanda a POST /api/errores-front, que los escribe en el log de Render con la
 * etiqueta "[front]". Se usa fetch y no la `api` de axios: un 401 de axios
 * cierra la sesión y un error al mandar errores no puede generar más errores.
 */

const LLAVE = 'erroresFront'
const MAXIMO = 50
const MISMO_ERROR_MS = 60_000
const ESPERA_ENVIO_MS = 5_000
const URL_ENVIO = '/api/errores-front'

const cargadaEn = Date.now()
let volvioEn = Date.now()
let reloj = null
let enviando = false

function leerCola() {
  try { return JSON.parse(localStorage.getItem(LLAVE) ?? '[]') || [] } catch { return [] }
}
function guardarCola(cola) {
  try { localStorage.setItem(LLAVE, JSON.stringify(cola.slice(-MAXIMO))) } catch { /* sin almacenamiento */ }
}

function instalada() {
  try {
    return window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true
  } catch { return false }
}

function contexto() {
  let perfil = null
  try { perfil = Number(localStorage.getItem('perfilActivo') ?? 0) } catch { /* nada */ }
  return {
    cuando: new Date().toISOString(),
    // El enlace de una invitación es la llave para entrar: no va al registro.
    ruta: (window.location.pathname || '/').replace(/^\/invitacion\/.*/, '/invitacion/…'),
    version: typeof __VERSION_APP__ !== 'undefined' ? __VERSION_APP__ : 'dev',
    instalada: instalada(),
    en_linea: navigator.onLine,
    red: navigator.connection?.effectiveType ?? '',
    abierta_min: Math.round((Date.now() - cargadaEn) / 60_000),
    volvio_seg: Math.round((Date.now() - volvioEn) / 1000),
    perfil,
  }
}

/**
 * Anota un error. `datos`: { tipo, mensaje, pila?, peticion?, status?, codigo? }.
 * Si el mismo error se repite en menos de un minuto, solo suma "veces".
 */
export function registrarError(datos) {
  try {
    const nuevo = { ...contexto(), ...datos, mensaje: String(datos.mensaje ?? '').slice(0, 300) }
    if (nuevo.pila) nuevo.pila = String(nuevo.pila).slice(0, 1500)
    const firma = [nuevo.tipo, nuevo.mensaje, nuevo.peticion ?? '', nuevo.status ?? ''].join('|')
    const cola = leerCola()
    const igual = cola.find(e => e.firma === firma && Date.now() - (e.ultimaVez ?? 0) < MISMO_ERROR_MS)
    if (igual) {
      igual.veces = (igual.veces ?? 1) + 1
      igual.ultimaVez = Date.now()
    } else {
      cola.push({ ...nuevo, firma, veces: 1, ultimaVez: Date.now() })
    }
    guardarCola(cola)
    programarEnvio()
  } catch { /* el registro nunca rompe la app */ }
}

function programarEnvio() {
  clearTimeout(reloj)
  reloj = setTimeout(enviar, ESPERA_ENVIO_MS)
}

export async function enviar() {
  if (enviando || !navigator.onLine) return
  const cola = leerCola()
  if (!cola.length) return
  enviando = true
  try {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' }
    const token = localStorage.getItem('token')
    if (token) headers.Authorization = `Bearer ${token}`
    const errores = cola.map(({ firma, ultimaVez, ...e }) => e)
    const res = await fetch(URL_ENVIO, { method: 'POST', headers, body: JSON.stringify({ errores }), keepalive: true })
    // Lo que llegó mientras se mandaba se queda para la próxima.
    if (res.ok) guardarCola(leerCola().filter(e => !cola.some(c => c.firma === e.firma && c.ultimaVez === e.ultimaVez)))
  } catch { /* sin red: se manda después */ } finally {
    enviando = false
  }
}

/** Para el interceptor de axios: anota la petición si vale la pena. */
export function registrarErrorDePeticion(err) {
  const cfg = err?.config ?? {}
  if (String(cfg.url ?? '').includes('errores-front')) return
  const status = err?.response?.status ?? null
  // 422 (validación), 404 y 409 son respuestas normales del negocio.
  if (status && status < 500 && ![401, 403, 419, 429].includes(status)) return
  if (err?.code === 'ERR_CANCELED') return
  const url = String(cfg.url ?? '').split('?')[0].replace(/(\/invitaciones\/).*/, '$1…')
  registrarError({
    tipo: 'peticion',
    mensaje: err?.response?.data?.message ?? err?.message ?? 'Error de petición',
    peticion: `${String(cfg.method ?? 'get').toUpperCase()} ${url}`,
    status,
    codigo: err?.code ?? '',
    silenciosa: !!cfg.silencioso,
  })
}

/**
 * Lo que la política de contenido (vercel.json) no deja cargar, o no dejaría
 * mientras está en modo aviso: "[front] csp" en Render. Una vez por sitio en cada
 * apertura, sin la dirección completa, y sin lo que meten las extensiones del
 * navegador de la persona, que no es de la app.
 */
const politicaVista = new Set()
function registrarPolitica(e) {
  const deExtension = /^[a-z-]*extension:/i
  if (deExtension.test(e.blockedURI) || deExtension.test(e.sourceFile ?? '')) return
  let que = e.blockedURI || 'inline'
  try { if (/^(https?|wss?):/i.test(que)) que = new URL(que).origin } catch { /* se deja como vino */ }
  const directiva = e.effectiveDirective || e.violatedDirective
  const clave = `${directiva}|${que}`
  if (politicaVista.has(clave) || politicaVista.size >= 20) return
  politicaVista.add(clave)
  registrarError({
    tipo: 'csp',
    mensaje: `${directiva} ${e.disposition === 'enforce' ? 'bloqueó' : 'bloquearía'} ${que}`,
    pila: e.sourceFile ? `${String(e.sourceFile).split('?')[0]}:${e.lineNumber}` : undefined,
  })
}

/** Se llama una vez al arrancar (main.js). */
export function instalarRegistroErrores(app, router) {
  window.addEventListener('error', (e) => {
    // Un <img> o <script> que no carga llega aquí sin `error`: no es de la app.
    if (!e.error && !e.message) return
    registrarError({ tipo: 'js', mensaje: e.message || String(e.error), pila: e.error?.stack })
  })
  window.addEventListener('unhandledrejection', (e) => {
    const r = e.reason
    // Las peticiones de axios ya las anota su interceptor.
    if (r?.isAxiosError) return
    registrarError({ tipo: 'promesa', mensaje: r?.message ?? String(r), pila: r?.stack })
  })
  document.addEventListener('securitypolicyviolation', registrarPolitica)
  const anterior = app.config.errorHandler
  app.config.errorHandler = (err, instancia, info) => {
    registrarError({
      tipo: 'vue',
      mensaje: `${err?.message ?? String(err)} (${info}${instancia?.$options?.__name ? ' en ' + instancia.$options.__name : ''})`,
      pila: err?.stack,
    })
    if (anterior) anterior(err, instancia, info)
    else console.error(err)
  }
  router.onError((err, to) => {
    registrarError({ tipo: 'pantalla', mensaje: `${err?.message ?? String(err)} → ${to?.path ?? ''}`, pila: err?.stack })
  })

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      volvioEn = Date.now()
      programarEnvio()
    } else {
      // Al irse a segundo plano: puede que el sistema no la deje volver.
      enviar()
    }
  })
  window.addEventListener('online', programarEnvio)
  // Lo que quedó guardado de la vez anterior.
  programarEnvio()
}
