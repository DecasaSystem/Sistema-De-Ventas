import api from './index'

// filtros: { orden, existencia } — el orden y el filtro de existencias van al
// servidor porque la lista llega paginada: ordenar aquí solo ordenaría lo cargado.
export const getInventario  = (tiendaId, search = '', page = 1, categoria = '', perPage = null, filtros = {}) =>
  api.get('/inventario', { params: {
    tienda_id: tiendaId, search, page,
    ...(categoria ? { categoria } : {}),
    ...(perPage ? { per_page: perPage } : {}),
    ...(filtros.orden && filtros.orden !== 'stock_desc' ? { orden: filtros.orden } : {}),
    ...(filtros.existencia ? { existencia: filtros.existencia } : {}),
    // El Excel pide lo que vale cada producto con sus variantes.
    ...(filtros.conValor ? { con_valor: 1 } : {}),
  } })

export const getDesgloseVariantes = (tiendaId) =>
  api.get('/inventario/desglose-variantes', { params: { tienda_id: tiendaId } })

// El total de una categoría (y, en "todas las tiendas", cuánto hay en cada
// una). Va aparte del listado porque este llega paginado y sumarlo en el
// front daría un total incompleto mientras no se haya cargado todo.
// Sin categoría = todo el inventario, con el reparto por categoría. Al
// supervisor le llega además la plata (valor, valor_apartado, valor_libre).
export const getResumenCategoria = (tiendaId, categoria) =>
  api.get('/inventario/resumen-categoria', { params: { tienda_id: tiendaId, ...(categoria ? { categoria } : {}) } })

// Categorías (supervisor): el nombre real con cuántos productos tiene, y
// renombrar/juntar. 409 con `existe` = ya hay otra con ese nombre; se manda
// otra vez con `juntar: true` si la persona confirma.
export const getGestionCategorias = () => api.get('/productos/categorias/gestion')
export const renombrarCategoria   = (data) => api.post('/productos/categorias/renombrar', data)

export const addStock    = (data) => api.post('/inventario/entrada', data)
export const removeStock = (data) => api.post('/inventario/salida',  data)

// Las medidas de una página de tarjetas y las telas de las que las tienen, en una
// sola petición: { variantes: { id: [...] }, configs: { id: [...] } }. Lo mismo que
// getVariantes y /variante-configs producto por producto.
export const getDetalleTarjetas = (ids, conVariantes, tiendaId) =>
  api.get('/inventario/detalle-tarjetas', {
    params: { ids, con_variantes: conVariantes, ...(tiendaId ? { tienda_id: tiendaId } : {}) },
    silencioso: true,
  })

// `silencioso` para cuando se pide una por cada tarjeta ya pintada: cada tarjeta
// muestra su propio aviso, y encender además la S global hacía que la pantalla
// pareciera cargar dos veces seguidas.
// `paraVenta`: lo que se puede vender —la medida aparte de la tela, con filas
// "tela por definir"—. Inventario no lo pide y ve el desglose de siempre.
export const getVariantes = (productoId, tiendaId, silencioso = false, paraVenta = false) =>
  api.get(`/productos/${productoId}/variantes`, {
    params: { tienda_id: tiendaId, ...(paraVenta ? { para_venta: 1 } : {}) },
    silencioso,
  })

export const crearVariante  = (productoId, data) =>
  api.post(`/productos/${productoId}/variantes`, data)

export const getVarianteUso = (productoId, varianteId) =>
  api.get(`/productos/${productoId}/variantes/${varianteId}/uso`)

export const eliminarVariante = (productoId, varianteId, reemplazarConId = null) =>
  api.delete(`/productos/${productoId}/variantes/${varianteId}`, { data: { reemplazar_con_id: reemplazarConId } })

export const addStockVariante = (data) => api.post('/inventario/variantes/entrada', data)

export const getMovimientos = (productoId, tiendaId = null) =>
  api.get(`/inventario/${productoId}/movimientos`, { params: { tienda_id: tiendaId } })

// Kardex: cada entrada, salida, apartado y soltado con el saldo que dejó.
// nivel: producto | variante (tela) | medida | combinacion; campo: disponible | reservada.
export const getKardex = (productoId, params = {}) =>
  api.get(`/inventario/${productoId}/kardex`, { params })

// Quién tiene reservado cada unidad: orden, tienda, vendedor y cliente.
// Sin tiendaId salen las de cualquier tienda (para el total de "todas").
export const getReservas = (productoId, tiendaId = null) =>
  api.get(`/inventario/${productoId}/reservas`, { params: { tienda_id: tiendaId } })

// Auditoría completa: cada producto+tienda donde "Reservado" no coincide con
// lo que de verdad hay comprometido. Solo supervisor.
export const getDescuadres = () => api.get('/inventario/descuadres')

// Deja "Reservado" en lo real. { producto_id, tienda_id } corrige uno solo;
// { todos: true } corrige todos los que salgan en ese momento.
export const corregirDescuadre = (payload) => api.post('/inventario/descuadres/corregir', payload)
