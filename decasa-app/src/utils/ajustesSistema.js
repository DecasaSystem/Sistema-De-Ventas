/**
 * Los interruptores de Gestión → Ajustes, leídos una vez por sesión de la app
 * para las pantallas que solo los consultan (Nueva orden, Detalle de la orden).
 * El servidor los vuelve a revisar siempre: esto solo decide qué se muestra.
 */
import { ref, watch } from 'vue'
import { getAjustesSistema } from '@/api/ajustes'
import { aplicarOpcionesFabricacion } from '@/constants/specsConfig'

// Lo de fábrica mientras se cargan (igual que AjustesSistema::DEFINICION).
const ajustes = ref({ tela_por_definir: true, tope_rebaja_consulta: 5 })
let cargados = null

// Las listas de fabricación (material, patas…) que se escogen en Gestión: se
// ponen en los selects apenas llegan o cuando Gestión las cambia.
watch(() => ajustes.value.opciones_fabricacion, aplicarOpcionesFabricacion)

export function useAjustesSistema() {
  if (!cargados) {
    cargados = getAjustesSistema({ silencioso: true })
      .then(({ data }) => { ajustes.value = { ...ajustes.value, ...data } })
      .catch(() => { cargados = null })
  }
  return ajustes
}
