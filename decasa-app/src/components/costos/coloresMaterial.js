/**
 * Colores para marcar materiales (usuario, 2026-11-10: "un color que represente cosas, por
 * ejemplo falta actualizar el precio"). Los colores son fijos (los mismos de
 * App\Support\ColoresMaterial); lo que significa cada uno se escribe en Costos → Materiales
 * y se trae una vez para todo el módulo.
 */
import { ref } from 'vue'
import api from '@/api'

// Estos no siguen la paleta del sistema (scripts/paleta.mjs): aquí el color es el dato.
export const COLORES = [
  { id: 'rojo',   nombre: 'Rojo',    punto: 'bg-[#dc2626]' },
  { id: 'ambar',  nombre: 'Ámbar',   punto: 'bg-[#f0a81f]' },
  { id: 'verde',  nombre: 'Verde',   punto: 'bg-[#22a35a]' },
  { id: 'azul',   nombre: 'Azul',    punto: 'bg-[#2563eb]' },
  { id: 'morado', nombre: 'Morado',  punto: 'bg-[#8b46d8]' },
  { id: 'gris',   nombre: 'Gris',    punto: 'bg-[#94a1b3]' },
]

const leyenda  = ref({})
let cargada    = null

/** Trae qué significa cada color (una vez; con `forzar` vuelve a pedirlo). */
export function cargarLeyenda(forzar = false) {
  if (!cargada || forzar) {
    cargada = api.get('/materiales/colores')
      .then(({ data }) => { leyenda.value = data.colores ?? {} })
      .catch(() => { cargada = null })
  }
  return cargada
}

export async function guardarLeyenda(colores) {
  const { data } = await api.put('/materiales/colores', { colores })
  leyenda.value = data.colores ?? {}
  return leyenda.value
}

export function useColoresMaterial() {
  const color = id => COLORES.find(c => c.id === id) ?? null
  // "Falta actualizar el precio", o el nombre del color si no le han puesto significado
  const significado = id => (leyenda.value[id] || '').trim() || color(id)?.nombre || ''
  return { COLORES, leyenda, color, significado, cargarLeyenda, guardarLeyenda }
}
