import { hayPeticionesEnVuelo } from '@/composables/useCargaGlobal'

// Lo que tarda en bajar y montarse la pantalla que se está abriendo.
const ARRANQUE_MS = 600
// Con mala señal no se espera para siempre: los contadores salen igual.
const TOPE_MS     = 4000

/**
 * Los contadores del menú y los avisos ceden el paso a la pantalla.
 *
 * Al abrir la app salían una decena de peticiones de fondo en el mismo
 * instante (surtidos, pasos, consultas, visitas, Redes, push) y la lista que la
 * persona quería ver hacía fila detrás de ellas en el servidor (2026-12-23).
 * Ahora salen cuando la pantalla ya recibió lo suyo, o a los TOPE_MS.
 */
export async function despuesDeLaPantalla(tarea) {
  const inicio = Date.now()
  const esperar = (ms) => new Promise(r => setTimeout(r, ms))
  await esperar(ARRANQUE_MS)
  while (hayPeticionesEnVuelo() && Date.now() - inicio < TOPE_MS) await esperar(150)
  return tarea()
}
