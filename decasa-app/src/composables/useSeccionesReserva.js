import { ref } from 'vue'
import { getSecciones } from '@/api/reserva'

/**
 * Los apartados de la Reserva (salas, bodegas…), compartidos entre Terminados y
 * Prefabricados. En el código son "secciones" porque "apartado" ya significa
 * reservado para una orden; en pantalla son "apartados".
 *
 * El estado vive fuera de los componentes a propósito: cambiar de pestaña en la
 * Reserva vuelve a montar la pantalla, y el apartado que se estaba mirando
 * ("estoy en la sala de atrás") tiene que seguir puesto.
 */
const secciones = ref([])          // [{ id, nombre, terminados, prefabricados }]
const sin       = ref({ terminados: 0, prefabricados: 0 })
const filtro    = ref('')          // '' = todo · 'sin' = sin apartado · id

let pedido = 0
async function cargar() {
  const mio = ++pedido
  try {
    const { data } = await getSecciones()
    if (mio !== pedido) return
    secciones.value = data.secciones ?? []
    sin.value       = data.sin ?? { terminados: 0, prefabricados: 0 }
    // Lo borraron (aquí o en otro aparato): se vuelve a ver todo.
    if (typeof filtro.value === 'number' && !secciones.value.some(s => s.id === filtro.value)) filtro.value = ''
    if (!secciones.value.length) filtro.value = ''
  } catch {
    // Sin apartados la Reserva funciona igual; no se molesta con un aviso.
  }
}

const nombreSeccion = (id) => secciones.value.find(s => s.id === id)?.nombre ?? 'Apartado'

/** Cuántas unidades de un grupo ({ total, secciones }) hay en lo que se está mirando. */
function unidadesAqui(total, donde = []) {
  if (filtro.value === '') return total
  if (filtro.value === 'sin') return Math.max(0, total - donde.reduce((s, d) => s + d.cantidad, 0))
  return donde.find(d => d.seccion_id === filtro.value)?.cantidad ?? 0
}

export function useSeccionesReserva() {
  return { secciones, sin, filtro, cargar, nombreSeccion, unidadesAqui }
}
