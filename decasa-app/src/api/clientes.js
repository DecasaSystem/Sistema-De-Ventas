import { hoyBogota } from '@/utils/fechas'
import api from './index'

export const getClientes = (params = {}) => api.get('/clientes', { params })
export const getCliente = (id) => api.get(`/clientes/${id}`)
export const getClienteOrdenes = (id, params = {}) => api.get(`/clientes/${id}/ordenes`, { params })
export const createCliente = (data) => api.post('/clientes', data)
export const updateCliente = (id, data) => api.put(`/clientes/${id}`, data)
export const eliminarCliente = (id) => api.delete(`/clientes/${id}`)
export const verificarDuplicadoCliente = (params, opciones = {}) => api.get('/clientes/verificar-duplicado', { params, ...opciones })

export async function exportarClientes({ tipo = '', search = '' } = {}) {
  const params = new URLSearchParams()
  if (tipo)   params.set('tipo', tipo)
  if (search) params.set('search', search)
  const res = await api.get(`/clientes/exportar?${params}`, { responseType: 'blob' })
  const url = window.URL.createObjectURL(new Blob([res.data]))
  const a   = document.createElement('a')
  const label = tipo === 'oficial' ? 'oficiales' : tipo === 'interesado' ? 'interesados' : 'todos'
  a.href     = url
  a.download = `clientes_${label}_${hoyBogota()}.xlsx`
  document.body.appendChild(a)
  a.click()
  a.remove()
  window.URL.revokeObjectURL(url)
}

export const CATEGORIAS_DISPONIBLES = [
  'Sofá',
  'Sofá modular',
  'Silla comedor',
  'Silla auxiliar',
  'Comedor',
  'Sofá cama',
  'Silla de barra',
  'Escritorio',
  'Mesas auxiliares',
  'Camas o colchones',
]

// Clientes de redes: quienes escribieron por WhatsApp/Instagram (ver ClienteRedController).
export const getClientesRedes = (params = {}) => api.get('/clientes-redes', { params })
export const getClienteRed = (id) => api.get(`/clientes-redes/${id}`)
export const createClienteRed = (data) => api.post('/clientes-redes', data)
export const updateClienteRed = (id, data) => api.put(`/clientes-redes/${id}`, data)
export const convertirClienteRed = (id) => api.post(`/clientes-redes/${id}/convertir`)
