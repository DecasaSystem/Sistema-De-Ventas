<script setup>
/**
 * Editor de las plantillas de Gestión → Documentos que son una lista de campos
 * (datos de la empresa, plazos de garantía, cotización, acta de satisfacción,
 * mensajes de WhatsApp). El servidor manda el esquema (EsquemasPlantillas):
 * qué campos hay, de qué tipo y qué datos se pueden poner entre llaves.
 *
 * Guarda su propio borrador y emite el contenido con la forma del servidor;
 * para cargar otro texto, el padre le cambia la `key`.
 */
import { ref, watch } from 'vue'
import api from '@/api'
import { rellenar, useTextosNegocio } from '@/utils/textosNegocio'
import { useToast } from '@/composables/useToast'
import IconoS from '@/components/common/IconoS.vue'

const props = defineProps({
  modelValue: { type: Object, required: true },
  campos:     { type: Array, required: true },   // [{ campo, tipo, etiqueta, ayuda, max, min, requerido }]
  datos:      { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])

// Los párrafos se editan como un texto, un renglón por párrafo.
const f = ref(Object.fromEntries(props.campos.map(c => {
  const v = props.modelValue[c.campo]
  return [c.campo, c.tipo === 'parrafos' ? (v ?? []).join('\n') : (v ?? '')]
})))

watch(f, () => {
  const out = {}
  for (const c of props.campos) {
    const v = f.value[c.campo]
    if (c.tipo === 'numero') out[c.campo] = v === '' || v === null ? '' : Number(v)
    else if (c.tipo === 'parrafos') out[c.campo] = String(v ?? '').split('\n').map(p => p.trim()).filter(Boolean)
    else if (c.tipo === 'multilinea') out[c.campo] = String(v ?? '').replace(/[ \t]+\n/g, '\n').trim()
    else out[c.campo] = String(v ?? '').trim()
  }
  emit('update:modelValue', out)
}, { deep: true })

// Con qué se ve el ejemplo de cada dato.
const EJEMPLO = {
  cliente: 'Ana', asesor: 'Laura Gómez',
  referencia: 'A-1520', enlace: 'https://…/firmar/abc123', valida_hasta: '30/10/2026',
}
// El nombre de la empresa es el de esta empresa (Fase 5: el código no trae ninguno).
const textos = useTextosNegocio()
const ejemplo = (t) => {
  const datos = { ...EJEMPLO, empresa: textos.empresa.nombre, empresa_completo: textos.empresa.nombre_completo }
  return rellenar(t, Object.fromEntries(props.datos.map(d => [d, datos[d] ?? d])))
}
const usaDatos = (c) => props.datos.length && ['texto', 'multilinea', 'parrafos'].includes(c.tipo)

const refs = {}
/** Pone {dato} donde está el cursor del campo. */
function insertar(c, d) {
  const el = refs[c.campo]
  const txt = `{${d}}`
  const actual = String(f.value[c.campo] ?? '')
  const ini = el?.selectionStart ?? actual.length
  const fin = el?.selectionEnd ?? ini
  f.value[c.campo] = actual.slice(0, ini) + txt + actual.slice(fin)
  requestAnimationFrame(() => { el?.focus(); el?.setSelectionRange(ini + txt.length, ini + txt.length) })
}

// ── Imagen (el logo de la empresa, Fase 5) ────────────────────────────────
// El valor es el enlace de Cloudinary o, el de antes, un archivo del servidor
// (img/logo.avif): ese no se puede mostrar desde aquí, así que se ve el que
// mandó el servidor con la sesión (empresa.logo_url).
const toast = useToast()
const inicial = Object.fromEntries(props.campos.map(c => [c.campo, props.modelValue[c.campo] ?? '']))
const subiendo = ref(null)
function logoDeLaSesion() {
  try { return JSON.parse(localStorage.getItem('usuario') ?? 'null')?.empresa?.logo_url ?? null } catch { return null }
}
function vistaImagen(c) {
  const v = String(f.value[c.campo] ?? '')
  if (!v) return null
  if (/^https:\/\//i.test(v)) return v
  return v === inicial[c.campo] ? logoDeLaSesion() : null
}
// Se sube el archivo tal cual (hasta 10 MB): comprimir lo pasa a JPG y un PNG
// con fondo transparente quedaría con fondo negro.
async function subirImagen(c, ev) {
  const archivo = ev.target.files?.[0]
  ev.target.value = ''
  if (!archivo) return
  if (!archivo.type.startsWith('image/')) { toast.error('Escoge una imagen (PNG o JPG).'); return }
  if (archivo.size > 10 * 1024 * 1024) { toast.error('La imagen pesa más de 10 MB.'); return }
  subiendo.value = c.campo
  try {
    const fd = new FormData()
    fd.append('foto', archivo, archivo.name || 'logo.png')
    fd.append('folder', 'empresa')
    const { data } = await api.post('/upload/foto', fd)
    f.value[c.campo] = data.url
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo subir la imagen.')
  } finally {
    subiendo.value = null
  }
}

const claseInput = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <div class="space-y-4">
    <div v-for="c in campos" :key="c.campo">
      <label :for="`campo-${c.campo}`" class="block text-xs font-semibold text-gray-600 mb-1">
        {{ c.etiqueta }}<span v-if="c.requerido" class="text-red-500"> *</span>
      </label>

      <input
        v-numero="'entero'"
        v-if="c.tipo === 'numero'" :id="`campo-${c.campo}`"
        v-model.number="f[c.campo]" type="number" :min="c.min" :max="c.max"
        :class="claseInput + ' max-w-[8rem]'"
      />
      <div v-else-if="c.tipo === 'imagen'" class="flex items-center gap-3">
        <div class="papel w-20 h-20 shrink-0 rounded-xl border border-gray-200 bg-white flex items-center justify-center overflow-hidden">
          <img v-if="vistaImagen(c)" :src="vistaImagen(c)" :alt="c.etiqueta" data-sin-visor class="max-w-full max-h-full object-contain p-1.5" />
          <span v-else class="text-[11px] text-gray-400 text-center px-1">{{ f[c.campo] ? 'Guardado' : 'Sin logo' }}</span>
        </div>
        <div class="flex flex-wrap gap-2">
          <label :for="`campo-${c.campo}`" class="inline-flex items-center gap-1.5 bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-2 cursor-pointer">
            <IconoS v-if="subiendo === c.campo" class="w-3.5 h-3.5 text-white" />
            {{ subiendo === c.campo ? 'Subiendo…' : (f[c.campo] ? 'Cambiar' : 'Subir') }}
          </label>
          <input :id="`campo-${c.campo}`" type="file" accept="image/png,image/jpeg,image/webp" class="hidden" :disabled="subiendo === c.campo" @change="subirImagen(c, $event)" />
          <button
            v-if="f[c.campo]" type="button" @click="f[c.campo] = ''"
            class="rounded-lg border border-gray-300 text-gray-600 text-xs font-semibold px-3 py-2 hover:bg-gray-100"
          >Quitar</button>
          <button
            v-if="inicial[c.campo] && f[c.campo] !== inicial[c.campo]" type="button" @click="f[c.campo] = inicial[c.campo]"
            class="rounded-lg text-gray-500 text-xs font-semibold px-2 py-2 hover:text-gray-700"
          >Deshacer</button>
        </div>
      </div>
      <input
        v-else-if="c.tipo === 'texto'" :id="`campo-${c.campo}`" :ref="el => (refs[c.campo] = el)"
        v-model="f[c.campo]" :maxlength="c.max" :class="claseInput"
      />
      <textarea
        v-else :id="`campo-${c.campo}`" :ref="el => (refs[c.campo] = el)"
        v-model="f[c.campo]" :rows="c.tipo === 'parrafos' ? 5 : 4" :class="claseInput + ' leading-relaxed'"
      />

      <p v-if="c.ayuda" class="text-[11px] text-gray-400 mt-1">{{ c.ayuda }}</p>

      <template v-if="usaDatos(c)">
        <div class="flex flex-wrap items-center gap-1.5 mt-1">
          <span class="text-[11px] text-gray-400">Insertar dato:</span>
          <button
            v-for="d in datos" :key="d" type="button" @click="insertar(c, d)"
            class="rounded-full border border-gray-300 px-2 py-0.5 text-[11px] font-semibold text-gray-600 hover:bg-gray-100"
          >{{ '{' + d + '}' }}</button>
        </div>
        <!-- Cómo queda con datos de ejemplo -->
        <div v-if="String(f[c.campo] ?? '').includes('{')" class="mt-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
          <p class="text-[10px] font-semibold text-gray-400 uppercase mb-0.5">Así queda (ejemplo)</p>
          <p class="text-xs text-gray-700 whitespace-pre-line break-words">{{ ejemplo(String(f[c.campo])) }}</p>
        </div>
      </template>
    </div>
  </div>
</template>
