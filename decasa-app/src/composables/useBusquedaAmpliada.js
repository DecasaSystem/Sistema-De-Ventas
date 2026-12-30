import { ref } from 'vue'

/**
 * Buscar con filtros puestos sin que "no aparece" parezca "no existe".
 *
 * Las pantallas recuerdan sus filtros y la búsqueda miraba solo adentro de
 * ellos, pero el buscador recomienda de toda la lista: se escogía un nombre
 * recomendado y no salía nada (usuario, 2026-12-29). Ahora, si con los filtros
 * no hay nada, se busca sin ellos y la pantalla lo dice (AvisoFiltrosBusqueda).
 *
 * @param {import('vue').Ref<string>}   busqueda
 * @param {import('vue').Ref<string[]>} puestos  Los filtros puestos, en palabras.
 */
export function useBusquedaAmpliada(busqueda, puestos) {
  // Lo que se ve salió de buscar sin los filtros. El Excel y las páginas que
  // siguen tienen que pedir lo mismo.
  const ampliada = ref(false)

  /**
   * @param {(sinFiltros: boolean) => Promise} traer  La petición de la lista.
   * @param {{ sigue?: boolean, vigente?: () => boolean }} opciones
   *   `sigue`: es una página más de lo que ya se ve. `vigente`: ¿sigue siendo
   *   este el último pedido? (si no, no se toca nada).
   */
  async function pedir(traer, { sigue = false, vigente = () => true } = {}) {
    if (sigue) return traer(ampliada.value)

    let r = await traer(false)
    let sinFiltros = false
    if (vigente() && !r.data.data?.length && busqueda.value.trim() && puestos.value.length) {
      const otra = await traer(true)
      if (otra.data.data?.length) { r = otra; sinFiltros = true }
    }
    if (vigente()) ampliada.value = sinFiltros
    return r
  }

  return { ampliada, pedir }
}
