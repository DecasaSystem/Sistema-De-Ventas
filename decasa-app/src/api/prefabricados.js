import api from './index'

// Prefabricados: piezas a medio hacer de la fábrica (esqueletos, asientos sin
// tapizar). No se venden: solo se cuentan. Ver PrefabricadoController.
// filtros: { search, producto_id, etapa, existencia: con|sin|bajo_minimo, archivados }
export const getPrefabricados         = (filtros = {}, opciones = {}) =>
  api.get('/prefabricados', { params: limpiar(filtros), ...opciones })
export const crearPrefabricado        = (data)       => api.post('/prefabricados', data)
export const editarPrefabricado       = (id, data)   => api.patch(`/prefabricados/${id}`, data)
export const activarPrefabricado      = (id, activo) => api.patch(`/prefabricados/${id}/activo`, { activo })
// tipo: entrada | salida | ajuste (cantidad = lo que se contó)
export const moverPrefabricado        = (id, data)   => api.post(`/prefabricados/${id}/movimiento`, data)
export const getMovimientosPrefabricado = (id)       => api.get(`/prefabricados/${id}/movimientos`)

function limpiar(obj) {
  return Object.fromEntries(Object.entries(obj).filter(([, v]) => v !== '' && v !== null && v !== undefined && v !== false))
}

// Fase 2: los que tienen unidades y sirven para ese producto, con los pasos
// que ya traen (salta_sugeridos) para marcarlos y que la persona los cambie.
export const getPrefabricadosParaProducto = (productoId, medida = null) =>
  api.get('/prefabricados/para-producto', { params: limpiar({ producto_id: productoId, medida }), silencioso: true })

// Por producto (usuario, 2026-12-11): la pantalla es la lista de productos del
// inventario, como la Reserva, y cada uno tiene su stock prefabricado.
export const getPrefabricadosPorProducto = (filtros = {}, opciones = {}) =>
  api.get('/prefabricados/productos', { params: limpiar(filtros), ...opciones })
// data: { tipo: entrada|salida|ajuste, cantidad, medida?, etapa?, motivo? }
export const moverStockPrefabricado = (productoId, data) => api.post(`/prefabricados/productos/${productoId}/stock`, data)
// Cuántos deberían haber siempre en esa medida (0 = sin mínimo).
export const minimoPrefabricado = (productoId, data) => api.post(`/prefabricados/productos/${productoId}/minimo`, data)
export const getMovimientosPrefabricadoProducto = (productoId) => api.get(`/prefabricados/productos/${productoId}/movimientos`)
// Atajo: pasar directo a Terminados de la Reserva. data: { cantidad, medida?, motivo? }
export const pasarATerminados = (productoId, data) => api.post(`/prefabricados/productos/${productoId}/terminar`, data)

// Los que no están en el inventario (usuario, 2026-12-12). Se crean con
// crearPrefabricado sin producto_ids; al pasar a Terminados o a producción el
// sistema les crea el producto apagado y "por completar".
export const asegurarProductoPrefabricado = (id) => api.post(`/prefabricados/${id}/producto`)
export const terminarPrefabricadoSuelto   = (id, data) => api.post(`/prefabricados/${id}/terminar`, data)
// Lo de "Agregar producto" de Inventario; lo prende y lo deja en las tiendas.
export const completarProductoPrefabricado = (productoId, data) => api.post(`/prefabricados/productos/${productoId}/completar`, data)

// "Nuevo" crea el producto con los datos que pide Inventario (sin precio ni
// tiendas: queda por completar) y su stock prefabricado (2026-12-21).
export const crearProductoPrefabricado = (data) => api.post('/prefabricados/producto-nuevo', data)
// Lo que ya tiene un producto por completar, para la hoja "Completar producto".
export const getDatosProductoPrefabricado = (productoId) => api.get(`/prefabricados/productos/${productoId}/datos`)
// Cambiar nombre, categoría, foto… después de creado (sin precio).
export const editarDatosProductoPrefabricado = (productoId, data) => api.patch(`/prefabricados/productos/${productoId}/datos`, data)
// Eliminar un producto creado en Prefabricados (por completar). Si ya se usó, se archiva.
export const eliminarProductoPrefabricado = (productoId) => api.delete(`/prefabricados/productos/${productoId}`)
// Un suelto de antes (sin producto): editarlo le crea su producto por completar con esos datos.
export const editarPrefabricadoSuelto   = (id, data) => api.post(`/prefabricados/${id}/editar`, data)
// Se creó como nuevo uno que ya existía: su stock pasa al producto correcto.
// data: { destino_id, que_pasa: dejar|eliminar, medidas: { filaId: medida } }
export const pasarAProducto = (origen, data) =>
  api.post(origen.suelto ? `/prefabricados/${origen.id}/pasar` : `/prefabricados/productos/${origen.id}/pasar`, data)
export const eliminarPrefabricadoSuelto = (id)       => api.delete(`/prefabricados/${id}`)
