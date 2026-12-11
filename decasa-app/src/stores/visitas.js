import { defineStore } from 'pinia'
import { ref } from 'vue'
import { getVisitasPendientes } from '@/api/visitas'

/**
 * Cuántas visitas o tareas le asignaron a esta persona y siguen pendientes:
 * el número del botón Citas en el Inicio (pedido del usuario, 2026-11-30).
 */
export const useVisitasStore = defineStore('visitas', () => {
  const pendientesCount = ref(0)

  async function cargar() {
    try {
      const { data } = await getVisitasPendientes()
      pendientesCount.value = Number(data?.cuantas) || 0
    } catch {
      pendientesCount.value = 0
    }
  }

  return { pendientesCount, cargar }
})
