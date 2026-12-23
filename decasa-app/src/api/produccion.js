import api from './index'

export const getProduccion = (params = {}) =>
  api.get('/produccion', { params })

// Fabricar contra stock: crea una producción para la Reserva de Fábrica.
export const producir = (data) =>
  api.post('/produccion/producir', data)

export const updateProduccion = (id, data) =>
  api.patch(`/produccion/${id}`, data)

// Pieza cancelada que el cliente vuelve a querer / que sale de la orden.
export const descancelarProduccion = (id) =>
  api.post(`/produccion/${id}/descancelar`)
export const quitarProduccionDeLaOrden = (id) =>
  api.post(`/produccion/${id}/quitar-de-la-orden`)
// Borrar del tablero una pieza cancelada que ya no espera nadie.
export const eliminarProduccion = (id) =>
  api.delete(`/produccion/${id}`)

// Pasos de producción (ebanista / tapicero)
export const getMisPasos = () =>
  api.get('/produccion/mis-pasos')

export const getHistorialPasos = () =>
  api.get('/produccion/historial-pasos')

export const completarPaso = (pasoId, data) =>
  api.patch(`/produccion/pasos/${pasoId}/completar`, data)

export const devolverPaso = (pasoId, data) =>
  api.patch(`/produccion/pasos/${pasoId}/devolver`, data)

// Devolver al taller una pieza que ya salió de él y no se ha entregado.
// El GET dice si se puede y a qué pasos se puede volver; el PATCH la devuelve.
export const opcionesRetorno = (produccionId) =>
  api.get(`/produccion/${produccionId}/retorno`)

export const regresarAlTaller = (produccionId, data) =>
  api.patch(`/produccion/${produccionId}/retorno`, data)

// A quién se puede poner en un paso, con su puntuación del taller. La línea
// —restauración o mueble nuevo— es lo que decide quiénes salen de primeros
// cuando el taller las lleva aparte.
export const getTrabajadoresTaller = (proceso, linea) =>
  api.get('/produccion/trabajadores', { params: { proceso, linea } })

// Apuntar quién está haciendo el paso, sin cerrarlo todavía.
export const asignarTrabajadoresPaso = (pasoId, trabajadores) =>
  api.patch(`/produccion/pasos/${pasoId}/trabajadores`, { trabajadores })

// Orden de producción de una pieza, lo que de verdad se gastó y el costo real (2026-12-22).
export const getOrdenProduccion  = (id) => api.get(`/produccion/${id}/orden-produccion`)
export const pdfOrdenProduccion  = (id) => api.get(`/produccion/${id}/orden-produccion/pdf`, { responseType: 'blob' })
export const confirmarConsumo    = (id, lineas) => api.post(`/produccion/${id}/consumo`, { lineas })
export const getMaterialesTaller = () => api.get('/produccion/materiales')
export const getSugeridoFabricar = () => api.get('/produccion/sugerido')
export const getCostoReal        = (params) => api.get('/costos/costo-real', { params })
export const guardarAlertaCosto  = (alerta_pct) => api.put('/costos/costo-real/ajustes', { alerta_pct })

// Programación de producción (2026-12-22): el plan del taller por día o semana.
// Se programa con producir({ ...lo de siempre, programar: { … } }).
export const getProgramaciones       = (params) => api.get('/produccion/programaciones', { params })
export const getProgramacionesAbiertas = () => api.get('/produccion/programaciones', { params: { abiertas: 1 } })
export const getProgramacion         = (id) => api.get(`/produccion/programaciones/${id}`)
export const cambiarProgramacion     = (id, data) => api.patch(`/produccion/programaciones/${id}`, data)
export const quitarProgramacion      = (id) => api.delete(`/produccion/programaciones/${id}`)
export const arrancarProgramacion    = (id) => api.post(`/produccion/programaciones/${id}/arrancar`)
export const pdfProgramacion         = (id) => api.get(`/produccion/programaciones/${id}/pdf`, { responseType: 'blob' })
export const arrancarPiezaProgramada = (id) => api.post(`/produccion/${id}/arrancar-programada`)
export const cambiarPiezaProgramada  = (id, data) => api.patch(`/produccion/${id}/programa`, data)

// Cuántas piezas hay en cada paso del taller, para el filtro por paso (2026-12-23).
export const getPorPaso = (params = {}) => api.get('/produccion/por-paso', { params })
