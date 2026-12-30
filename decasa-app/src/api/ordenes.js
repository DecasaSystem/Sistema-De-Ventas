import api from './index'

export const getOrdenes = (params = {}, opciones = {}) => api.get('/ordenes', { params, ...opciones })
// Cuántos mensajes del chat tiene sin leer cada orden (marca en la lista).
export const getChatsSinLeer = () => api.get('/mensajes-de-ordenes/sin-leer', { silencioso: true })
// La burbuja de mensajes: los chats por contestar, y darlos por leídos.
export const getChatsPendientes = () => api.get('/mensajes-de-ordenes/pendientes', { silencioso: true })
// `contestado`: el botón "Marcar leído" (quita la burbuja); sin eso, solo se vio.
export const marcarChatVisto    = (ordenId, contestado = false) => api.post(`/ordenes/${ordenId}/mensajes/visto`, { contestado }, { silencioso: true })
export const marcarChatsVistos  = (hasta) => api.post('/mensajes-de-ordenes/visto', { hasta }, { silencioso: true })
// "¿Quisiste decir…?" del buscador: en segundo plano, sin encender la barra.
// Los vendedores del filtro de la lista: los de las órdenes que uno ve.
export const getVendedoresOrdenes = () => api.get('/ordenes/vendedores', { silencioso: true })
export const getSugerenciasOrdenes = (q) => api.get('/ordenes/sugerencias', { params: { q }, silencioso: true })
export const getOrden = (id) => api.get(`/ordenes/${id}`)
export const updateEstado = (id, estado, extra = {}) => api.patch(`/ordenes/${id}/estado`, { estado, ...extra })
/** Antes de cancelar: qué órdenes bajarían de número si se anula sin dejar hueco. */
export const previsualizarAnulacion = (id) => api.get(`/ordenes/${id}/anulacion`)
export const getPagos = (id) => api.get(`/ordenes/${id}/pagos`)
export const registrarPago = (id, data) => api.post(`/ordenes/${id}/pagos`, data)
export const editarPago = (pagoId, data) => api.patch(`/pagos/${pagoId}`, data)

// Cambios de dinero que pide un vendedor y aprueba un supervisor.
// `cambios` = { cambios_orden?, pago?: {id, monto, metodo, referencia} }
export const revisarCambiosDePlata = (ordenId, cambios) => api.post(`/ordenes/${ordenId}/solicitudes-cambio/revisar`, cambios)
export const crearSolicitudCambio  = (ordenId, datos)   => api.post(`/ordenes/${ordenId}/solicitudes-cambio`, datos)
export const getSupervisoresSolicitud = ()               => api.get('/solicitudes-cambio/supervisores', { silencioso: true })
export const getSolicitudesCambio  = (ordenId)          => api.get(`/ordenes/${ordenId}/solicitudes-cambio`, { silencioso: true })
export const aprobarSolicitudCambio  = (id)             => api.post(`/solicitudes-cambio/${id}/aprobar`)
export const rechazarSolicitudCambio = (id, respuesta)  => api.post(`/solicitudes-cambio/${id}/rechazar`, { respuesta })
export const cancelarSolicitudCambio = (id)             => api.post(`/solicitudes-cambio/${id}/cancelar`)
// El anticipo de una orden que quedó sin él, desde editar.
export const registrarAnticipo = (id, data) => api.post(`/ordenes/${id}/anticipo`, data)
export const descargarPdfOrden = (id) => api.get(`/ordenes/${id}/pdf`, { responseType: 'blob' })

/** Acta de satisfacción firmada por quien recibió la entrega. */
// Con `entregaId` sale el acta de esa entrega en particular: una orden
// entregada por partes tiene un acta por cada viaje.
export const descargarActaEntrega = (id, entregaId) => api.get(`/ordenes/${id}/acta-entrega`, { responseType: 'blob', params: entregaId ? { entrega: entregaId } : {} })
// La hoja de entrega para imprimir: lo que va, el total y lo que se cobra.
// Qué lista: con `entregaId`, lo cargado en ese viaje; con `lineas`
// ([{orden_item_id, cantidad}], lo marcado en la cola de Despacho), eso; sin
// nada, lo que ya está listo para entregar (lo del taller va como pendiente).
function paramsHojaEntrega(entregaId, lineas) {
  if (entregaId) return { entrega: entregaId }
  if (lineas?.length) return { lineas: JSON.stringify(lineas) }
  return {}
}
export const descargarOrdenEntrega = (id, entregaId, lineas) => api.get(`/ordenes/${id}/orden-entrega`, { responseType: 'blob', params: paramsHojaEntrega(entregaId, lineas) })
// Lo mismo que imprime, en datos: la vista previa antes de descargar.
export const vistaPreviaOrdenEntrega = (id, entregaId, lineas) => api.get(`/ordenes/${id}/orden-entrega`, { params: { ...paramsHojaEntrega(entregaId, lineas), formato: 'json' } })
// `documentos`: 'orden' (lo de siempre), 'anexo' (solo el anexo firmado) o
// 'ambos' (los dos en un solo correo).
export const reenviarCotizacion = (id, email = null, documentos = null) =>
  api.post(`/ordenes/${id}/reenviar-cotizacion`, {
    ...(email ? { email } : {}),
    ...(documentos ? { documentos } : {}),
  })
export const asignarFechasEntrega = (id, items, extra = {}) =>
  api.patch(`/ordenes/${id}/fechas-entrega`, { items, ...extra })
export const editarOrden = (id, data) => api.patch(`/ordenes/${id}`, data)
export const confirmarCotizacion = (id, data) => api.post(`/ordenes/${id}/confirmar-cotizacion`, data)
export const completarBorrador = (id, data) => api.post(`/ordenes/${id}/completar-borrador`, data)
export const eliminarBorrador = (id) => api.delete(`/ordenes/${id}`)
/** Antes de eliminar una venta (supervisor): si se puede, qué se lleva y qué se correría. */
export const previsualizarEliminacion = (id) => api.get(`/ordenes/${id}/eliminacion`)
/** Eliminar una venta (supervisor). data: { motivo, correr_numeracion } */
export const eliminarOrden = (id, data) => api.delete(`/ordenes/${id}`, { data })
/** Historial de órdenes eliminadas (supervisor). */
export const getOrdenesEliminadas = (params = {}) => api.get('/ordenes-eliminadas', { params })
export const buscarProductos = (search = '', tiendaId = null) =>
  api.get('/productos', { params: { search, ...(tiendaId ? { tienda_id: tiendaId } : {}) } })
export const getTiendas = () => api.get('/tiendas')
/** Con las cerradas (cada una trae `activa`): solo para sacar lo que quedó en ellas. */
export const getTiendasConCerradas = () => api.get('/tiendas', { params: { con_cerradas: 1 } })

// Fijar una orden para tenerla de primeras. Es un marcador personal:
// cada quien arma el suyo y no ve el de los demás.
export const fijarOrden  = (id) => api.post(`/ordenes/${id}/fijar`)
export const quitarFijada = (id) => api.delete(`/ordenes/${id}/fijar`)

// Deshace una entrega marcada por error y devuelve el producto al inventario.
// Solo supervisor, y no aplica a las que entregó un conductor (tienen acta).
export const revertirEntrega = (id, motivo) =>
  api.patch(`/ordenes/${id}/revertir-entrega`, { motivo })

// El cliente devuelve algo ya entregado y lo cambia por otra cosa. Reabre la
// orden: lo devuelto deja de cobrarse, lo que ya pagó queda a su favor y el
// producto nuevo se agrega despues con la edicion normal.
export const cambiarProductoEntregado = (id, payload) =>
  api.post(`/ordenes/${id}/cambiar-producto`, payload)

// La plata que el cliente tiene pagada de más: devolvérsela (supervisor, hasta
// el saldo a favor; queda como pago negativo) y la lista de órdenes con saldo
// a favor (supervisor o facturación).
export const devolverPlata = (id, payload) => api.post(`/ordenes/${id}/devolver-plata`, payload)
// Pasar el saldo a favor a otra orden: las que lo pueden recibir (las del mismo
// cliente, o buscando con `q` las de otra persona, solo supervisor) y el
// traspaso. No toca la caja.
export const destinosSaldoAFavor = (id, q) => api.get(`/ordenes/${id}/saldo-a-favor/destinos`, { params: q ? { q } : {} })
// Lo que se puede usar de anticipo en Nueva orden: { cliente_id } o { q }.
export const getSaldosParaUsar = (params) => api.get('/saldos-a-favor/para-usar', { params, silencioso: true })
export const aplicarSaldoAFavor = (id, payload) => api.post(`/ordenes/${id}/aplicar-saldo`, payload)
export const marcarRecogeEnTienda = (id, recoge) => api.patch(`/ordenes/${id}/recoge-en-tienda`, { recoge })
export const getSaldosAFavor = (params = {}) => api.get('/saldos-a-favor', { params })

// ── Numeración (solo supervisor) ─────────────────────────────────────────────
// Convertir una orden a serie (FV2/R) y, si se pide, correr los consecutivos
// de las siguientes para no dejar el hueco. Se previsualiza antes de aplicar:
// correr números no se deshace con un botón.
export const previsualizarNumeracion = (id, serie, correr) =>
  api.get(`/ordenes/${id}/numeracion`, { params: { serie, correr: correr ? 1 : 0 } })
export const convertirSerie = (id, payload) =>
  api.post(`/ordenes/${id}/numeracion/convertir`, payload)
export const cambiarNumeroOrden = (id, numero) =>
  api.patch(`/ordenes/${id}/numeracion`, { numero_orden: numero })

// La venta era del 31 y se subió el 1: la pasa al día que de verdad fue.
// Solo super admin. data: { fecha: 'YYYY-MM-DD', motivo }
export const cambiarFechaVenta = (id, data) => api.patch(`/ordenes/${id}/fecha-venta`, data)
// A una orden ya entregada se le olvidó un producto que el cliente sí se
// llevó: entra ya entregado y la orden sube. Solo super admin.
// data: { tipo: 'catalogo'|'otro', producto_id, variante_id, combo_config_id,
//         sale_de: 'tienda'|'ninguna', tienda_id, nombre, cantidad, precio_unitario, motivo }
export const agregarProductoEntregado = (id, data) => api.post(`/ordenes/${id}/agregar-entregado`, data)
