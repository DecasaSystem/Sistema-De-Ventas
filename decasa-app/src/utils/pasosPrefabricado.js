// Pasos del taller cuando la pieza arranca desde un prefabricado (fase 2).
// Los pasos son [{ tipo_proceso, orden }] en el orden en que se hacen.

const renumerar = (lista) => lista.map((p, i) => ({ ...p, orden: i + 1 }))

/** Quita los pasos que el prefabricado ya trae. */
export function quitarPasos(lista, claves) {
  return renumerar(lista.filter(p => !claves.includes(p.tipo_proceso)))
}

/** Al dejar de usarlo, esos pasos vuelven adelante (son los primeros del taller). */
export function devolverPasos(lista, claves) {
  const faltan = claves.filter(c => !lista.some(p => p.tipo_proceso === c))
  return renumerar([...faltan.map(c => ({ tipo_proceso: c })), ...lista])
}

/** Lo que se le manda al servidor; los saltados son los que siguen fuera. */
export function datosPrefabricado(eleccion, lista) {
  if (!eleccion) return {}
  return {
    prefabricado_id:       eleccion.id,
    prefabricado_cantidad: eleccion.cantidad,
    prefabricado_salta:    eleccion.sugeridos.filter(c => !lista.some(p => p.tipo_proceso === c)),
  }
}
