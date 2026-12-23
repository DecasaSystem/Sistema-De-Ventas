// Conciliación bancaria (2026-12-22): cuentas, extractos y cruce con los pagos.
import api from './index'

export const getCuentasBancarias = () => api.get('/conciliacion/cuentas')
export const crearCuentaBancaria = (data) => api.post('/conciliacion/cuentas', data)
export const editarCuentaBancaria = (id, data) => api.patch(`/conciliacion/cuentas/${id}`, data)
export const getCuentasParaPagar = () => api.get('/cuentas-bancarias/para-pagar', { silencioso: true })

function formulario(archivo, mapeo) {
  const fd = new FormData()
  fd.append('archivo', archivo)
  if (mapeo) {
    for (const [k, v] of Object.entries(mapeo)) {
      if (v !== null && v !== undefined && v !== '') fd.append(`mapeo[${k}]`, v)
    }
  }
  return fd
}
export const leerExtracto = (cuentaId, archivo, mapeo = null) =>
  api.post(`/conciliacion/cuentas/${cuentaId}/leer`, formulario(archivo, mapeo))
export const importarExtracto = (cuentaId, archivo, mapeo) =>
  api.post(`/conciliacion/cuentas/${cuentaId}/importar`, formulario(archivo, mapeo))

export const getLineasExtracto = (cuentaId, estado) => api.get(`/conciliacion/cuentas/${cuentaId}/lineas`, { params: { estado } })
export const getExtractos = (cuentaId) => api.get(`/conciliacion/cuentas/${cuentaId}/extractos`)
export const getSinLlegar = () => api.get('/conciliacion/sin-llegar')
export const getCandidatosLinea = (id, buscar = '') => api.get(`/conciliacion/lineas/${id}/candidatos`, { params: { buscar: buscar || undefined } })
export const confirmarLinea = (id, pagoId) => api.post(`/conciliacion/lineas/${id}/confirmar`, { pago_id: pagoId })
export const ignorarLinea = (id, nota) => api.post(`/conciliacion/lineas/${id}/ignorar`, { nota })
export const soltarLinea = (id) => api.post(`/conciliacion/lineas/${id}/soltar`)
