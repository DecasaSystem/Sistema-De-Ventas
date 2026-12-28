import axios from 'axios'
import { iniciarPeticion, terminarPeticion } from '@/composables/useCargaGlobal'
import { registrarErrorDePeticion } from '@/utils/registroErrores'
import { conMemoria } from '@/utils/memoriaCatalogos'

const api = axios.create({
  baseURL: '/api',
  headers: { 'Content-Type': 'application/json' },
})

// Las listas que piden todas las pantallas (tiendas, categorías…) se recuerdan un rato.
api.defaults.adapter = conMemoria(axios.getAdapter(api.defaults.adapter))

// Las peticiones que corren solas (sondeos, refrescos por WebSocket) se marcan
// con `silencioso: true` para que no enciendan la barra: el usuario no pidió
// nada y verla parpadear cada 12 segundos desconcierta.
api.interceptors.request.use((config) => {
  const token = localStorage.getItem('token')
  if (token) config.headers.Authorization = `Bearer ${token}`
  // Un archivo va como archivo. Con el 'application/json' de arriba, axios
  // convierte el FormData en JSON y la foto se pierde por el camino: el
  // servidor contesta 422 "falta la foto". Pasaba al subir páginas de un
  // catálogo y la foto de una pieza que vuelve al taller, que no ponían el
  // tipo a mano como las demás. Se pone el mismo que ellas ya usan y que
  // funciona: con él, axios deja que el navegador agregue el separador.
  if (typeof FormData !== 'undefined' && config.data instanceof FormData) {
    config.headers['Content-Type'] = 'multipart/form-data'
  }
  // Una consulta (GET) que se queda colgada —celular que cambió de wifi a datos,
  // señal que se cae a mitad— dejaba la pantalla cargando para siempre: axios no
  // trae límite. Render corta cualquier petición a los ~100 s, así que pasado ese
  // tiempo no va a llegar nada: mejor el error, que la pantalla ya sabe mostrar
  // y permite reintentar. Solo a las consultas: una subida de video por datos
  // lentos puede tardar más y no se corta. Quien necesite otro, lo pasa.
  if (config.timeout == null || config.timeout === 0) {
    if ((config.method || 'get').toLowerCase() === 'get') config.timeout = 100_000
  }
  if (!config.silencioso) {
    config.contadaEnBarra = true
    iniciarPeticion()
  }
  return config
}, (err) => {
  // Si el interceptor falla antes de salir, hay que soltar el contador o la
  // barra se queda encendida para siempre.
  if (err.config?.contadaEnBarra) terminarPeticion()
  return Promise.reject(err)
})

api.interceptors.response.use(
  (res) => {
    if (res.config?.contadaEnBarra) terminarPeticion()
    return res
  },
  (err) => {
    if (err.config?.contadaEnBarra) terminarPeticion()
    // Red caída, timeout, 5xx, 401/403/429: al registro de errores (lo que en
    // el celular se ve como "Error al guardar…" y no dice qué pasó).
    registrarErrorDePeticion(err)
    if (err.response?.status === 401) {
      // Que la pantalla de entrada diga qué pasó, en vez de aparecer de la nada.
      // No si la persona está saliendo ella misma (ver logout en stores/auth).
      if (localStorage.getItem('token') && !sessionStorage.getItem('saliendo')) {
        sessionStorage.setItem('sesionCerrada', '1')
      }
      localStorage.removeItem('token')
      localStorage.removeItem('usuario')
      localStorage.removeItem('perfiles')
      localStorage.removeItem('perfilActivo')
      // 'perfilAlt' se mantiene para restaurar el doble perfil en el próximo login
      window.location.href = '/login'
    }
    // Algo grave (roles, pagar nómina, correos): se pide otra vez la contraseña y
    // se repite la petición. El servidor no alcanzó a guardar nada (ClaveReciente).
    if (err.response?.status === 409 && err.response.data?.pide_clave && !err.config?._claveConfirmada) {
      return pedirClaveYSeguir(err)
    }
    // Se le acabó el plazo del código para entrar: la app muestra cómo activarlo.
    if (err.response?.status === 403 && err.response.data?.falta_segundo_paso) {
      window.dispatchEvent(new Event('falta-segundo-paso'))
    }
    // Un día que el negocio no abre (CalendarioNegocio en el servidor: domingo,
    // festivo, día especial): se pregunta aquí, una sola vez para toda la app
    // (citas, visitas, rutas), y si dice que sí se vuelve a mandar igual.
    if (err.response?.status === 422 && err.response.data?.errors?.dia_cerrado && !err.config?._diaCerradoPreguntado) {
      return preguntarDiaCerrado(err)
    }
    return Promise.reject(err)
  }
)

async function pedirClaveYSeguir(err) {
  const { pedirClave } = await import('@/composables/usePedirClave')
  if (!await pedirClave()) {
    err.claveCancelada = true
    // Lo que muestra la pantalla que lo pidió.
    err.response.data.message = 'No se hizo el cambio: falta confirmarlo con tu contraseña.'
    return Promise.reject(err)
  }
  const config = { ...err.config, _claveConfirmada: true }
  if (typeof config.data === 'string' && config.data) config.data = JSON.parse(config.data)
  return api.request(config)
}

async function preguntarDiaCerrado(err) {
  const errores = err.response.data.errors
  const mensaje = Object.entries(errores).find(([k]) => k !== 'dia_cerrado')?.[1]?.[0]
    ?? err.response.data.message
  const { confirmar } = await import('@/composables/useConfirmar')
  const ok = await confirmar(`${mensaje}\n\n¿Programarlo igual para ese día?`, {
    titulo: 'Ese día no se abre',
    boton: 'Programar igual',
    cancelar: 'Cambiar la fecha',
    tono: 'aviso',
  })
  if (!ok) {
    err.diaCerradoCancelado = true
    return Promise.reject(err)
  }
  const config = { ...err.config, _diaCerradoPreguntado: true }
  if (config.data instanceof FormData) {
    config.data.append('aunque_este_cerrado', '1')
  } else {
    const cuerpo = typeof config.data === 'string' ? JSON.parse(config.data || '{}') : (config.data ?? {})
    config.data = { ...cuerpo, aunque_este_cerrado: true }
  }
  return api.request(config)
}

export default api
