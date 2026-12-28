<script setup>
/**
 * La política de privacidad, sin sesión. El texto se cambia en Gestión →
 * Documentos. Google la enlaza desde la pantalla de "Entrar con Google".
 */
import { ref, onMounted } from 'vue'
import api from '@/api'
import AppSpinner from '@/components/common/AppSpinner.vue'

const p = ref(null)
const fallo = ref(false)

async function cargar() {
  fallo.value = false
  try {
    p.value = (await api.get('/public/privacidad', { silencioso: true })).data
  } catch {
    fallo.value = true
  }
}
onMounted(cargar)

/** Los renglones que empiezan con "- " van en lista; lo demás, en párrafos. */
function bloques(texto) {
  const salida = []
  for (const linea of texto.split('\n').map(l => l.trim()).filter(Boolean)) {
    if (!linea.startsWith('- ')) salida.push({ parrafo: linea })
    else if (salida.at(-1)?.lista) salida.at(-1).lista.push(linea.slice(2))
    else salida.push({ lista: [linea.slice(2)] })
  }
  return salida
}
const fecha = (d) => new Date(`${d}T12:00:00-05:00`).toLocaleDateString('es-CO', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'America/Bogota' })
</script>

<template>
  <div class="min-h-screen bg-gray-50 px-4 py-8">
    <main class="max-w-2xl mx-auto space-y-6">
      <RouterLink :to="{ name: 'que-es-sodege' }" class="inline-flex items-center gap-2 text-sm font-semibold text-gray-700">
        <img src="/sodege_logo.png" alt="" class="logo-app h-9 w-auto object-contain" /> SODEGE
      </RouterLink>
      <h1 class="text-2xl font-bold text-gray-900">Política de privacidad</h1>

      <AppSpinner v-if="!p && !fallo" />
      <div v-else-if="fallo" class="text-sm text-gray-700">
        No se pudo cargar. <button type="button" @click="cargar" class="font-semibold text-blue-600 py-1">Intentar de nuevo</button>
      </div>

      <template v-else>
        <div class="text-sm text-gray-700 leading-relaxed space-y-1">
          <p>Responde por los datos: <span class="font-semibold text-gray-900">{{ p.responsable }}</span><template v-if="p.nit">, NIT {{ p.nit }}</template>.</p>
          <p v-if="p.direccion">Dirección: {{ p.direccion }}</p>
          <p v-if="p.telefono">Teléfono: {{ p.telefono }}</p>
          <p v-if="p.correo">Correo de contacto: <a :href="`mailto:${p.correo}`" class="text-blue-600 font-semibold break-words">{{ p.correo }}</a></p>
          <p v-if="p.desde" class="text-gray-500">Vigente desde el {{ fecha(p.desde) }}</p>
        </div>

        <section v-for="s in p.secciones" :key="s.titulo" class="space-y-2">
          <h2 class="text-lg font-bold text-gray-900">{{ s.titulo }}</h2>
          <template v-for="(b, i) in bloques(s.texto)" :key="i">
            <ul v-if="b.lista" class="list-disc pl-5 space-y-1 text-sm text-gray-700 leading-relaxed">
              <li v-for="l in b.lista" :key="l">{{ l }}</li>
            </ul>
            <p v-else class="text-sm text-gray-700 leading-relaxed">{{ b.parrafo }}</p>
          </template>
        </section>
      </template>
    </main>
  </div>
</template>
