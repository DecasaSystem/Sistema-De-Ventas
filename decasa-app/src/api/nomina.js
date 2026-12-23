import api from '@/api'

export const getSueldos        = (incluirInactivos = false) => api.get('/nomina/sueldos', { params: incluirInactivos ? { incluir_inactivos: 1 } : {} })
export const crearSueldo       = (payload) => api.post('/nomina/sueldos', payload)
export const actualizarSueldo  = (id, payload) => api.patch(`/nomina/sueldos/${id}`, payload)
export const eliminarSueldo    = (id) => api.delete(`/nomina/sueldos/${id}`)

// Lo que la empresa paga por detrás (aportes y prestaciones). Todo configurable
// porque la ley cambia: conceptos, y el porcentaje con la fecha desde la que rige.
export const getConceptosEmpleador   = (incluirInactivos = false) =>
  api.get('/nomina/conceptos-empleador', { params: incluirInactivos ? { incluir_inactivos: 1 } : {} })
export const crearConceptoEmpleador  = (payload) => api.post('/nomina/conceptos-empleador', payload)
export const editarConceptoEmpleador = (id, payload) => api.patch(`/nomina/conceptos-empleador/${id}`, payload)
export const agregarTarifaConcepto   = (id, payload) => api.post(`/nomina/conceptos-empleador/${id}/tarifas`, payload)
export const quitarTarifaConcepto    = (tarifaId) => api.delete(`/nomina/conceptos-empleador/tarifas/${tarifaId}`)
export const guardarAjustesConceptos = (payload) => api.put('/nomina/conceptos-empleador/ajustes', payload)

// Los ciclos no se crean: el backend los calcula del calendario y devuelve
// lo que ya está cerrado y sin cobrar.
export const getPagosPendientes = () => api.get('/nomina/pagos/pendientes')
export const pagar              = (usuarioId, fechaInicio, observaciones = null) =>
  api.post('/nomina/pagos', { usuario_id: usuarioId, fecha_inicio: fechaInicio, observaciones })
// Se manda la lista exacta que se tiene en pantalla, no un "paga todo".
export const pagarLote          = (pagos) => api.post('/nomina/pagos/lote', { pagos })
export const getHistorialPagos  = (params = {}) => api.get('/nomina/pagos', { params })
export const deshacerPago       = (id) => api.delete(`/nomina/pagos/${id}`)

export const getAusencias      = (params = {}) => api.get('/nomina/ausencias', { params })
export const crearAusencia     = (payload) => api.post('/nomina/ausencias', payload)
// Incapacidad médica: misma tabla que la falta, pero solo descuenta el
// auxilio de transporte por día en vez del día completo.
export const crearIncapacidad  = (payload) => api.post('/nomina/ausencias', { ...payload, tipo: 'incapacidad' })
export const eliminarAusencia  = (id) => api.delete(`/nomina/ausencias/${id}`)

export const getAjustes        = (params = {}) => api.get('/nomina/ajustes', { params })
export const crearAjuste       = (payload) => api.post('/nomina/ajustes', payload)
export const eliminarAjuste    = (id) => api.delete(`/nomina/ajustes/${id}`)

// Horas extra y recargos: se anotan horas con su tipo; el valor lo calcula el
// servidor (valor hora × factor del tipo ese día) al liquidar el ciclo.
export const getHorasExtra        = (params = {}) => api.get('/nomina/horas-extra', { params })
export const crearHoraExtra       = (payload) => api.post('/nomina/horas-extra', payload)
export const editarHoraExtra      = (id, payload) => api.patch(`/nomina/horas-extra/${id}`, payload)
export const eliminarHoraExtra    = (id) => api.delete(`/nomina/horas-extra/${id}`)
export const getTiposHoraExtra    = (incluirInactivos = false) =>
  api.get('/nomina/horas-extra/tipos', { params: incluirInactivos ? { incluir_inactivos: 1 } : {} })
export const crearTipoHoraExtra   = (payload) => api.post('/nomina/horas-extra/tipos', payload)
export const editarTipoHoraExtra  = (id, payload) => api.patch(`/nomina/horas-extra/tipos/${id}`, payload)
export const agregarTarifaHoraExtra = (id, payload) => api.post(`/nomina/horas-extra/tipos/${id}/tarifas`, payload)
export const quitarTarifaHoraExtra  = (tarifaId) => api.delete(`/nomina/horas-extra/tarifas/${tarifaId}`)

// Lo que el trabajador produjo, que es lo que suma para el bono.
export const getProducciones     = (params = {}) => api.get('/nomina/producciones', { params })
export const crearProduccion     = (payload) => api.post('/nomina/producciones', payload)
export const eliminarProduccion  = (id) => api.delete(`/nomina/producciones/${id}`)

// Esquemas de bonificación: el tope y la escalera de metas.
export const getBonificaciones      = (incluirInactivas = false) =>
  api.get('/nomina/bonificaciones', { params: incluirInactivas ? { incluir_inactivas: 1 } : {} })
export const crearBonificacion      = (payload) => api.post('/nomina/bonificaciones', payload)
export const actualizarBonificacion = (id, payload) => api.patch(`/nomina/bonificaciones/${id}`, payload)
export const eliminarBonificacion   = (id) => api.delete(`/nomina/bonificaciones/${id}`)
export const guardarCuadroBono      = (id, payload) => id ? api.put(`/nomina/bonificaciones/${id}/cuadro`, payload) : api.post('/nomina/bonificaciones/cuadro', payload)
export const agregarMeta            = (bonificacionId, payload) => api.post(`/nomina/bonificaciones/${bonificacionId}/metas`, payload)
export const actualizarMeta         = (id, payload) => api.patch(`/nomina/metas/${id}`, payload)
export const eliminarMeta           = (id) => api.delete(`/nomina/metas/${id}`)

// ── Préstamos que se descuentan solos por cuotas ─────────────────────────────
export const getPrestamos   = (usuarioId = null, incluirSaldados = false) =>
  api.get('/nomina/prestamos', { params: { usuario_id: usuarioId, incluir_saldados: incluirSaldados ? 1 : 0 } })
export const crearPrestamo  = (payload) => api.post('/nomina/prestamos', payload)
export const editarPrestamo = (id, payload) => api.patch(`/nomina/prestamos/${id}`, payload)
export const borrarPrestamo = (id) => api.delete(`/nomina/prestamos/${id}`)
// Lo que el trabajador paga por fuera de la nómina.
export const abonarPrestamo = (id, payload) => api.post(`/nomina/prestamos/${id}/abonos`, payload)
export const quitarAbonoPrestamo = (id, abonoId) => api.delete(`/nomina/prestamos/${id}/abonos/${abonoId}`)

// ── Prestaciones (prima, cesantías, intereses, vacaciones) y liquidaciones ──
// Lo que se debe lo calcula el servidor con lo provisionado en cada pago.
export const getPrestaciones        = (tipo, fecha) => api.get('/nomina/prestaciones', { params: { tipo, fecha } })
export const pagarPrestacion        = (payload) => api.post('/nomina/prestaciones/pagar', payload)
export const getVacaciones          = () => api.get('/nomina/prestaciones/vacaciones')
export const registrarVacaciones    = (payload) => api.post('/nomina/prestaciones/vacaciones', payload)
// Hasta cuándo descansa y qué día vuelve (salta domingos y festivos), antes de guardar.
export const getFechasVacaciones    = (params) => api.get('/nomina/prestaciones/vacaciones/fechas', { params })
export const getHistorialPrestaciones = (params = {}) => api.get('/nomina/prestaciones/historial', { params })
export const anularPrestacion       = (id, motivo) => api.post(`/nomina/prestaciones/${id}/anular`, { motivo })
export const getAjustesPrestaciones = () => api.get('/nomina/prestaciones/ajustes')
export const guardarAjustesPrestaciones = (payload) => api.put('/nomina/prestaciones/ajustes', payload)
export const getLiquidaciones       = () => api.get('/nomina/liquidaciones')
export const calcularLiquidacion    = (payload) => api.post('/nomina/liquidaciones/calcular', payload)
export const registrarLiquidacion   = (payload) => api.post('/nomina/liquidaciones', payload)
export const anularLiquidacion      = (id, motivo) => api.post(`/nomina/liquidaciones/${id}/anular`, { motivo })
export const pdfLiquidacion         = (id) => api.get(`/nomina/liquidaciones/${id}/pdf`, { responseType: 'blob' })
export const pdfDesprendible        = (pagoId) => api.get(`/nomina/pagos/${pagoId}/desprendible`, { responseType: 'blob' })
export const pdfCertificadoLaboral  = (empleadoId, params) => api.get(`/nomina/empleados/${empleadoId}/certificado`, { params, responseType: 'blob' })

// ── Trabajo del taller: lo que hizo cada uno en Producción, para su hoja ──
// params: { periodicidad, fecha } o { desde, hasta }; en el PDF, usuario_id opcional.
export const getTrabajoTaller = (params) => api.get('/nomina/trabajo-taller', { params })
export const pdfTrabajoTaller = (params) => api.get('/nomina/trabajo-taller/pdf', { params, responseType: 'blob' })

// ── Adelantos de sueldo: se entrega antes y el pago del ciclo lo descuenta ──
export const getAdelantos   = (usuarioId) => api.get('/nomina/adelantos', { params: { usuario_id: usuarioId } })
export const darAdelanto    = (payload) => api.post('/nomina/adelantos', payload)
export const quitarAdelanto = (id) => api.delete(`/nomina/adelantos/${id}`)
