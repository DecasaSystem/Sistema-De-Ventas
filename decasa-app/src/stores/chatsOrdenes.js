import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { getChatsPendientes, marcarChatVisto, marcarChatsVistos } from '@/api/ordenes'
import { useNotificacionesStore } from '@/stores/notificaciones'

/**
 * Los chats de órdenes que la persona tiene por contestar (la burbuja).
 *
 * Son sus avisos `orden_mensaje` con la marca `por_contestar`. Contestar o
 * marcar aquí también los deja leídos en la campana, pero no al revés: verlos en
 * la orden o en la campana no los da por contestados.
 */
export const useChatsOrdenesStore = defineStore('chatsOrdenes', () => {
  const notif = useNotificacionesStore()

  const chats = ref([])      // [{ orden_id, referencia, cliente, total, mencion, aviso_id, autor, texto, created_at }]
  const total = computed(() => chats.value.reduce((s, c) => s + c.total, 0))

  // Cambia con cada pedido y con cada cosa que se quita: una respuesta que
  // salió antes de eso traería de vuelta la burbuja recién contestada.
  let turno = 0

  async function cargar() {
    const mio = ++turno
    try {
      const { data } = await getChatsPendientes()
      if (mio === turno) chats.value = data?.chats ?? []
    } catch { /* sin señal: se queda lo que había y se intenta con el próximo aviso */ }
  }

  function yaContestados(avisos) {
    notif.marcarLeidasLocal(avisos.map(n => n.id))
    avisos.forEach(n => { n.datos.por_contestar = false })
  }

  function tiene(ordenId) {
    return chats.value.some(c => c.orden_id === Number(ordenId))
  }

  /** Ya se contestó o se vio: se quita de una. `antesDe`: hasta qué mensaje. */
  function quitar(ordenId, antesDe = Infinity) {
    const id = Number(ordenId)
    const suyos = notif.items.filter(n => n.tipo === 'orden_mensaje' && n.datos?.por_contestar
      && Number(n.datos?.orden_id) === id && Number(n.datos?.mensaje_id ?? 0) < antesDe)
    if (!suyos.length && !tiene(id)) return
    turno++
    chats.value = chats.value.filter(c => c.orden_id !== id)
    yaContestados(suyos)
    // Por si entró otro mensaje mientras tanto.
    cargar()
  }

  async function marcarLeido(ordenId) {
    const { data } = await marcarChatVisto(ordenId, true)
    notif.marcarLeidasLocal(data?.leidas ?? [])
    quitar(ordenId)
  }

  async function marcarTodos() {
    if (!chats.value.length) return
    const { data } = await marcarChatsVistos(Math.max(...chats.value.map(c => c.aviso_id)))
    turno++
    chats.value = []
    const ids = new Set(data?.leidas ?? [])
    yaContestados(notif.items.filter(n => ids.has(n.id)))
    cargar()
  }

  function limpiar() { turno++; chats.value = [] }

  return { chats, total, cargar, tiene, quitar, marcarLeido, marcarTodos, limpiar }
})
