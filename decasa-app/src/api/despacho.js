import api from './index'

export const colaDespacho            = ()       => api.get('/despacho/cola')
// Solo el número de la cola, para el menú.
export const conteoColaDespacho     = ()       => api.get('/despacho/cola/conteo', { silencioso: true })
export const asignados               = (params) => api.get('/despacho/asignados', { params })
export const asignar                 = (data)   => api.post('/despacho/asignar', data)
export const conductores             = ()       => api.get('/despacho/conductores')
export const camiones                = ()       => api.get('/camiones')
export const crearCamion             = (d)      => api.post('/camiones', d)
export const actualizarCamion        = (id, d)  => api.patch(`/camiones/${id}`, d)
// Rutas (borradores)
export const listarRutas             = ()       => api.get('/despacho/rutas')
export const crearRuta               = (d)      => api.post('/despacho/rutas', d)
export const actualizarRuta          = (id, d)  => api.patch(`/despacho/rutas/${id}`, d)
export const eliminarRuta            = (id)     => api.delete(`/despacho/rutas/${id}`)
export const agregarOrdenARuta       = (id, d)  => api.post(`/despacho/rutas/${id}/ordenes`, d)
export const quitarOrdenDeRuta       = (id, iid) => api.delete(`/despacho/rutas/${id}/ordenes/${iid}`)
// El flete de un viaje extra ya programado (entrega por partes).
export const fijarFleteViaje         = (entregaId, flete) => api.patch(`/despacho/entregas/${entregaId}/flete`, { flete })
// La nota de una parada (vacía = quitarla).
export const fijarNotaParada         = (entregaId, nota) => api.patch(`/despacho/entregas/${entregaId}/nota`, { nota })
export const reordenarRuta           = (id, d)  => api.patch(`/despacho/rutas/${id}/reordenar`, d)
export const enviarRuta              = (id, d)  => api.patch(`/despacho/rutas/${id}/enviar`, d)
export const historialDespacho       = (params) => api.get('/despacho/historial', { params })
export const detalleDespacho         = (id)     => api.get(`/despacho/${id}`)
export const misEntregas             = ()       => api.get('/despacho/mis-entregas')
export const historialMisEntregas    = (params) => api.get('/despacho/mis-entregas/historial', { params })
export const detalleEntrega          = (id)     => api.get(`/despacho/mis-entregas/${id}`)
export const registrarPagoEntrega    = (id, fd) => api.post(`/despacho/mis-entregas/${id}/pago`, fd, {
  headers: { 'Content-Type': 'multipart/form-data' },
})
export const marcarEntregado         = (id)     => api.patch(`/despacho/mis-entregas/${id}/entregar`)
export const iniciarRuta             = (id)     => api.patch(`/despacho/mis-entregas/rutas/${id}/iniciar`)
export const reprogramarRuta         = (id, d)  => api.patch(`/despacho/${id}/reprogramar`, d)
// La hoja de ruta para imprimir: paradas, productos y cobros.
export const descargarHojaRuta       = (id)     => api.get(`/despacho/${id}/hoja-ruta`, { responseType: 'blob' })
// Las órdenes de entrega de todas las paradas de la ruta, una por hoja, en un PDF.
export const descargarOrdenesEntregaRuta = (id)  => api.get(`/despacho/${id}/ordenes-entrega`, { responseType: 'blob' })
export const despachoPorOrden        = (id)     => api.get(`/despacho/por-orden/${id}`)
// Todas las entregas ya hechas de una orden (puede haber varias, por partes).
export const entregasDeOrden         = (id)     => api.get(`/despacho/entregas-de/${id}`)
export const deshacerEntrega         = (entregaId, motivo) => api.post(`/despacho/entregas/${entregaId}/deshacer`, { motivo })
// Qué va en una entrega abierta, antes de entregarla: lo que imprime la orden de entrega.
export const fijarLineasEntrega      = (id, lineas) => api.patch(`/despacho/mis-entregas/${id}/lineas`, { lineas })

// Entrega directa: el vendedor/supervisor dueño entrega su propia orden sin
// ruta ni conductor. Devuelve { despacho_item_id } para abrir la misma
// pantalla de entrega del conductor.
export const crearEntregaDirecta     = (ordenId) => api.post('/despacho/entrega-directa', { orden_id: ordenId })
export const cancelarEntregaDirecta  = (ordenId) => api.delete(`/despacho/entrega-directa/${ordenId}`)
