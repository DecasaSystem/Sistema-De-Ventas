<script setup>
// Hoja para asignar (o corregir / reasignar) una visita o tarea.
// La fecha y la hora son opcionales: muchas visitas son "cuando pueda".
import { ref, computed, watch, onMounted } from 'vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { useToast } from '@/composables/useToast'
import { hoyBogota } from '@/utils/fechas'
import { crearVisita, editarVisita, getPersonasParaVisitas } from '@/api/visitas'

const props = defineProps({
  visita: { type: Object, default: null }, // null = nueva
})
const emit = defineEmits(['cerrar', 'guardada'])
const toast = useToast()

const personas  = ref([])
const guardando = ref(false)
const errores   = ref({})
const fechaMinima = hoyBogota()

const vacio = () => ({
  tipo: 'visita', titulo: '', asignado_a_id: '', nombre_cliente: '', telefono: '',
  direccion: '', fecha: '', hora: '', detalle: '', orden: '',
})
const form = ref(vacio())

watch(() => props.visita, (v) => {
  form.value = v
    ? {
        tipo: v.tipo, titulo: v.titulo, asignado_a_id: v.asignado_a_id,
        nombre_cliente: v.nombre_cliente ?? '', telefono: v.telefono ?? '', direccion: v.direccion ?? '',
        fecha: v.fecha ?? '', hora: v.hora ?? '', detalle: v.detalle ?? '', orden: v.orden?.referencia ?? '',
      }
    : vacio()
}, { immediate: true })

const editando = computed(() => !!props.visita)
const listo = computed(() => form.value.titulo.trim() && form.value.asignado_a_id)

onMounted(async () => {
  try {
    const { data } = await getPersonasParaVisitas()
    personas.value = data
  } catch {
    toast.error('No se pudo cargar la lista de personas')
  }
})

function etiqueta(p) {
  return p.tienda ? `${p.nombre} · ${p.tienda}` : p.nombre
}

async function guardar() {
  if (!listo.value) return
  guardando.value = true
  errores.value = {}
  const f = form.value
  const datos = {
    tipo: f.tipo, titulo: f.titulo.trim(), asignado_a_id: Number(f.asignado_a_id),
    nombre_cliente: f.nombre_cliente || null, telefono: f.telefono || null, direccion: f.direccion || null,
    fecha: f.fecha || null, hora: f.fecha && f.hora ? f.hora : null, detalle: f.detalle || null,
    // "#4301" y "R-1098" sirven; vacío = sin orden. Si es la misma, no se manda.
    ...(f.orden.trim() !== (props.visita?.orden?.referencia ?? '') ? { orden: f.orden.trim() || null } : {}),
  }
  try {
    const { data } = editando.value
      ? await editarVisita(props.visita.id, datos)
      : await crearVisita(datos)
    toast.success(editando.value ? 'Visita actualizada' : 'Visita asignada')
    emit('guardada', data)
  } catch (e) {
    errores.value = e.response?.data?.errors ?? {}
    toast.error(e.response?.data?.message || 'No se pudo guardar la visita')
  } finally {
    guardando.value = false
  }
}

const campo = 'w-full border border-gray-200 rounded-xl px-3 py-2.5 text-sm bg-white focus:outline-none focus:border-blue-400'
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[92vh] flex flex-col">
        <div class="flex items-center justify-between px-4 pt-4 pb-3 border-b border-gray-100">
          <h2 class="text-base font-bold text-gray-800">{{ editando ? 'Editar visita' : 'Asignar visita o tarea' }}</h2>
          <button @click="emit('cerrar')" class="p-1 text-gray-400 hover:text-gray-600" aria-label="Cerrar">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <form @submit.prevent="guardar" class="px-4 py-4 space-y-4 overflow-y-auto">
          <!-- Visita o tarea -->
          <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
            <button v-for="t in [{ k: 'visita', l: '📍 Visita' }, { k: 'tarea', l: '📋 Tarea' }]" :key="t.k" type="button"
                    @click="form.tipo = t.k"
                    :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold transition-colors',
                             form.tipo === t.k ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
              {{ t.l }}
            </button>
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">¿Qué hay que hacer? *</label>
            <input v-model="form.titulo" type="text" maxlength="200" required :class="campo"
                   placeholder="Ej: Cotizar restauración del comedor" />
            <p v-if="errores.titulo" class="text-xs text-red-600 mt-1">{{ errores.titulo[0] }}</p>
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">¿Quién la hace? *</label>
            <select v-model="form.asignado_a_id" required :class="campo">
              <option value="" disabled>Escoge a la persona</option>
              <option v-for="p in personas" :key="p.id" :value="p.id">{{ etiqueta(p) }}</option>
            </select>
            <p v-if="errores.asignado_a_id" class="text-xs text-red-600 mt-1">{{ errores.asignado_a_id[0] }}</p>
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">Cliente</label>
              <input v-model="form.nombre_cliente" type="text" maxlength="200" :class="campo" placeholder="Ej: Rosa Martínez" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">Teléfono</label>
              <input v-numero="'tel'" v-model="form.telefono" type="tel" maxlength="30" :class="campo" placeholder="3001234567" />
            </div>
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Dirección</label>
            <input v-model="form.direccion" type="text" maxlength="300" :class="campo" placeholder="Ej: Cra 14 # 20-30, barrio…" />
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">Fecha <span class="font-normal text-gray-400">(opcional)</span></label>
              <input v-model="form.fecha" type="date" :min="editando ? undefined : fechaMinima" :class="campo" />
              <AvisoDiaCerrado :fecha="form.fecha" que="La visita" @usar="f => form.fecha = f" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">Hora <span class="font-normal text-gray-400">(opcional)</span></label>
              <input v-model="form.hora" type="time" :disabled="!form.fecha" :class="[campo, !form.fecha && 'opacity-50']" />
            </div>
          </div>
          <p v-if="!form.fecha" class="text-[11px] text-gray-400 -mt-2">Sin fecha queda como "cuando pueda" y no sale en el calendario.</p>

          <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Detalle <span class="font-normal text-gray-400">(opcional)</span></label>
            <textarea v-model="form.detalle" rows="3" maxlength="2000" :class="[campo, 'resize-none']"
                      placeholder="Qué hay que mirar, a quién preguntar, qué llevar…" />
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Orden <span class="font-normal text-gray-400">(opcional)</span></label>
            <input v-model="form.orden" type="text" maxlength="30" :class="campo" placeholder="Ej: R-1098 o 4301" />
            <p v-if="errores.orden" class="text-xs text-red-600 mt-1">{{ errores.orden[0] }}</p>
          </div>

          <button type="submit" :disabled="guardando || !listo"
                  class="w-full py-3 bg-blue-600 text-white text-sm font-bold rounded-xl hover:bg-blue-700 transition-colors disabled:opacity-50">
            {{ guardando ? 'Guardando…' : (editando ? 'Guardar cambios' : 'Asignar') }}
          </button>
        </form>
      </div>
    </div>
  </Teleport>
</template>
