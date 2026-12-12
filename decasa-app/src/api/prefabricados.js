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
export const getMovimientosPrefabricadoProducto = (productoId) => api.get(`/prefabricados/productos/${productoId}/movimientos`)
// Atajo: pasar directo a Terminados de la Reserva. data: { cantidad, medida?, motivo? }
export const pasarATerminados = (productoId, data) => api.post(`/prefabricados/productos/${productoId}/terminar`, data)
