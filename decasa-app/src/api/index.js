import axios from 'axios'
import { iniciarPeticion, terminarPeticion } from '@/composables/useCargaGlobal'
import { registrarErrorDePeticion } from '@/utils/registroErrores'

const api = axios.create({
  baseURL: '/api',
  headers: { 'Content-Type': 'application/json' },
})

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
      localStorage.removeItem('token')
      localStorage.removeItem('usuario')
      localStorage.removeItem('perfiles')
      localStorage.removeItem('perfilActivo')
      // 'perfilAlt' se mantiene para restaurar el doble perfil en el próximo login
      window.location.href = '/login'
    }
    return Promise.reject(err)
  }
)

export default api
