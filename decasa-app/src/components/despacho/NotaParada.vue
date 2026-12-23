<script setup>
/**
 * La nota de una parada: "llega después de las 11", "timbrar en la portería".
 *
 * Dos usos: al armar el viaje (todavía no existe la parada, se guarda con ella:
 * `v-model`) y sobre una parada ya creada (`entrega-id`), donde se guarda aquí
 * mismo y el servidor le avisa al conductor si la ruta ya salió.
 */
import { ref, nextTick } from 'vue'
import IconoS from '@/components/common/IconoS.vue'
import { ChatBubbleBottomCenterTextIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import { fijarNotaParada } from '@/api/despacho'
import { useToast } from '@/composables/useToast'

const props = defineProps({
  modelValue: { type: String, default: '' },
  entregaId:  { type: Number, default: null },
})
const emit = defineEmits(['update:modelValue', 'guardada'])

const toast     = useToast()
const abierta   = ref(false)
const texto     = ref('')
const guardando = ref(false)
const campo     = ref(null)

async function abrir() {
  texto.value   = props.modelValue ?? ''
  abierta.value = true
  await nextTick()
  campo.value?.focus()
}

async function guardar() {
  if (guardando.value) return
  guardando.value = true
  try {
    const { data } = await fijarNotaParada(props.entregaId, texto.value.trim())
    emit('guardada', data.nota)
    abierta.value = false
    toast.success(data.nota ? 'Nota guardada' : 'Nota quitada')
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar la nota')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <!-- Va dentro de tarjetas que se tocan: nada de aquí debe seleccionar u abrir. -->
  <div class="min-w-0" @click.stop>
    <!-- Al armar el viaje -->
    <template v-if="!entregaId">
      <textarea
        v-if="abierta || modelValue"
        ref="campo"
        :value="modelValue"
        @input="emit('update:modelValue', $event.target.value)"
        rows="2"
        maxlength="500"
        aria-label="Nota para el conductor"
        placeholder="Nota para el conductor (ej. llega después de las 11)"
        class="w-full border border-amber-200 bg-amber-50 rounded-lg px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-amber-400 resize-none"
      />
      <button v-else type="button" @click="abrir" class="flex items-center gap-1 text-xs font-medium text-amber-700 py-1">
        <ChatBubbleBottomCenterTextIcon class="w-4 h-4" />
        Nota para el conductor
      </button>
    </template>

    <!-- Sobre una parada que ya existe -->
    <template v-else-if="abierta">
      <textarea
        ref="campo"
        v-model="texto"
        rows="2"
        maxlength="500"
        aria-label="Nota para el conductor"
        placeholder="Nota para el conductor (ej. llega después de las 11)"
        class="w-full border border-amber-200 bg-amber-50 rounded-lg px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-amber-400 resize-none"
      />
      <div class="flex justify-end gap-3 mt-1">
        <button type="button" @click="abierta = false" class="text-xs text-gray-500">Cancelar</button>
        <button type="button" @click="guardar" :disabled="guardando" class="bg-blue-600 text-white rounded-lg px-3 py-1 text-xs font-semibold disabled:opacity-50 flex items-center gap-1">
          <IconoS v-if="guardando" class="w-3.5 h-3.5" />
          Guardar nota
        </button>
      </div>
    </template>
    <button
      v-else-if="modelValue"
      type="button"
      @click="abrir"
      title="Cambiar la nota"
      class="w-full text-left flex items-start gap-1.5 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2"
    >
      <ChatBubbleBottomCenterTextIcon class="w-4 h-4 text-amber-700 flex-shrink-0 mt-0.5" />
      <span class="flex-1 min-w-0 text-sm text-amber-800 whitespace-pre-line break-words">{{ modelValue }}</span>
      <PencilSquareIcon class="w-3.5 h-3.5 text-amber-700 flex-shrink-0 mt-0.5" />
    </button>
    <button v-else type="button" @click="abrir" class="flex items-center gap-1 text-xs font-medium text-amber-700 py-1">
      <ChatBubbleBottomCenterTextIcon class="w-4 h-4" />
      Nota para el conductor
    </button>
  </div>
</template>
