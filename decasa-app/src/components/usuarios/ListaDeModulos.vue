<script setup>
/**
 * Los módulos de un trabajador: la misma lista al crear y al editar, completa
 * para cualquier rol (usuario, 2026-12-18). Cambia los campos del formulario
 * que recibe. Qué hay en la lista: utils/modulosDeVenta.js.
 *
 * Con `paraRol` es la de Gestión → Roles: lo que se marca es lo que trae el rol.
 */
import { computed } from 'vue'
import { CAMPOS_DEL_ROL, GRUPOS_DE_MODULOS, modulosDelRol } from '@/utils/modulosDeVenta'

const props = defineProps({
  form: { type: Object, required: true },
  rol: { type: Object, default: null },
  sinTienda: { type: Boolean, default: false },
  editando: { type: Boolean, default: false },
  paraRol: { type: Boolean, default: false },
})

const ctx = computed(() => ({
  arquetipo: props.rol?.arquetipo ?? '', sinTienda: props.sinTienda, editando: props.editando, paraRol: props.paraRol,
}))
const delRol = computed(() => modulosDelRol(props.rol))
const puedeVenirDelRol = new Set(CAMPOS_DEL_ROL)
const grupos = computed(() => GRUPOS_DE_MODULOS.map(g => ({ ...g, modulos: g.modulos.filter(m => m.si?.(ctx.value) ?? true) })))

function origen(campo) {
  if (props.paraRol || !puedeVenirDelRol.has(campo)) return ''
  const trae = delRol.value.includes(campo)
  if (!!props.form[campo] === trae) return trae ? 'del rol' : ''
  return trae ? 'quitado' : 'agregado'
}
const COLOR = {
  'del rol': 'bg-gray-100 text-gray-500', agregado: 'bg-blue-100 text-blue-700', quitado: 'bg-amber-100 text-amber-700',
}

// Un permiso con `vaEn` se pregunta debajo del primero de esos módulos prendido.
const sueltos = (g) => g.modulos.filter(m => !m.vaEn)
const prendidos = (g) => sueltos(g).filter(m => props.form[m.campo]).length
const dondeVa = (x) => x.vaEn?.find(c => props.form[c])
const dentroDe = (m) => props.form[m.campo]
  ? [...(m.dentro ?? []), ...GRUPOS_DE_MODULOS.flatMap(g => g.modulos.filter(x => dondeVa(x) === m.campo))].filter(d => d.si?.(ctx.value) ?? true)
  : []

// Solo lo que está a la vista: lo de adentro de un módulo apagado no cuenta.
const hayAjustes = computed(() => grupos.value.some(g => sueltos(g).some(m =>
  [m, ...dentroDe(m)].some(x => ['agregado', 'quitado'].includes(origen(x.campo))))))
function dejarComoElRol() {
  for (const c of CAMPOS_DEL_ROL) props.form[c] = delRol.value.includes(c)
}
</script>

<template>
  <section class="space-y-3">
    <div v-if="!paraRol" class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <p class="text-sm font-semibold text-gray-800">Módulos</p>
        <p class="text-xs text-gray-500">
          Arranca con los del rol{{ rol?.nombre ? ` ${rol.nombre}` : '' }}. Puedes darle o quitarle cualquiera.
        </p>
      </div>
      <button v-if="hayAjustes" type="button" @click="dejarComoElRol" class="text-xs font-semibold text-blue-600 hover:text-blue-700 shrink-0 py-0.5">
        Dejar como el rol
      </button>
    </div>

    <div v-for="g in grupos" :key="g.titulo" class="border border-gray-200 rounded-xl px-3 py-2.5">
      <div class="flex items-center justify-between gap-2">
        <p class="text-xs font-semibold text-gray-500">{{ g.titulo }}</p>
        <p class="text-xs text-gray-400">{{ prendidos(g) }} de {{ sueltos(g).length }}</p>
      </div>
      <p v-if="g.ayuda" class="text-xs text-gray-500 mt-0.5">{{ g.ayuda }}</p>

      <div class="mt-1 divide-y divide-gray-100">
        <div v-for="m in sueltos(g)" :key="m.campo" class="py-2">
          <label class="flex items-start gap-3 cursor-pointer">
            <input type="checkbox" v-model="form[m.campo]" class="mt-0.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
            <span class="min-w-0 flex-1">
              <span class="flex items-center gap-2">
                <span class="text-sm font-medium text-gray-700">{{ m.nombre }}</span>
                <span v-if="origen(m.campo)" :class="['text-[11px] font-semibold rounded-full px-1.5 py-0.5 whitespace-nowrap', COLOR[origen(m.campo)]]">{{ origen(m.campo) }}</span>
              </span>
              <span class="block text-xs text-gray-500">{{ m.ayuda }}</span>
              <span v-if="form[m.campo] && m.nota?.(ctx)" class="block text-xs text-amber-700 mt-0.5">{{ m.nota(ctx) }}</span>
            </span>
          </label>

          <label v-for="d in dentroDe(m)" :key="d.campo" class="flex items-start gap-3 cursor-pointer mt-2 ml-7">
            <input type="checkbox" v-model="form[d.campo]" class="mt-0.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
            <span class="min-w-0">
              <span class="flex items-center gap-2">
                <span class="text-sm font-medium text-gray-700">{{ d.nombre }}</span>
                <span v-if="origen(d.campo)" :class="['text-[11px] font-semibold rounded-full px-1.5 py-0.5 whitespace-nowrap', COLOR[origen(d.campo)]]">{{ origen(d.campo) }}</span>
              </span>
              <span class="block text-xs text-gray-500">{{ d.ayuda }}</span>
            </span>
          </label>
        </div>
      </div>
    </div>

    <p class="text-xs text-gray-500">
      Herramientas y Citas los ve todo el mundo. Trabajadores y Gestión son solo de
      supervisores. Los pasos del taller se asignan en Producción → Procesos.
    </p>
  </section>
</template>
