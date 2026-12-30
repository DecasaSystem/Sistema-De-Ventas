<script setup>
/**
 * "¿Cómo lo hago?": los pasos para activar el código, para quien nunca ha usado
 * una app de códigos (usuario, 2026-12-28: "para que Margarita sepa cómo
 * hacerlo"). Se abre encima de lo que se está haciendo y no lo borra.
 * Si cambian los botones de ActivarCodigo o CodigosDeRespaldo, cambiar aquí.
 */
import { ref, computed, watch, nextTick, onUnmounted } from 'vue'
import { XMarkIcon, QuestionMarkCircleIcon } from '@heroicons/vue/24/outline'

const esIphone  = /iPhone|iPad/i.test(navigator.userAgent)
const enCelular = esIphone || /Android/i.test(navigator.userAgent)
const TIENDA = esIphone
  ? { nombre: 'App Store', enlace: 'https://apps.apple.com/app/google-authenticator/id388497605' }
  : { nombre: 'Play Store', enlace: 'https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2' }

const abierta = ref(false)
const desde   = ref(enCelular ? 'celular' : 'computador')
const cerrar  = ref(null)

const pasos = computed(() => [
  {
    titulo: 'Instala Google Authenticator en tu celular',
    lineas: [`${enCelular ? `Está en la ${TIENDA.nombre}` : 'Está en la Play Store (Android) o en la App Store (iPhone)'} y es gratis. Fíjate que diga "Google LLC": hay otras parecidas que cobran.`],
    descargar: enCelular,
  },
  {
    titulo: 'Ábrela una vez',
    lineas: ['Te deja entrar con tu cuenta de Google o seguir sin cuenta. Con tu cuenta, los códigos no se pierden si cambias de celular.'],
  },
  {
    titulo: 'Vuelve a SODEGE y toca Activar',
    lineas: ['Si te pide la contraseña, es la misma con la que entras a SODEGE.'],
  },
  desde.value === 'celular'
    ? {
        titulo: 'Toca "Abrir en la app de códigos"',
        lineas: ['Se abre la app y te pregunta si quieres agregar la cuenta: di que sí.'],
        aparte: {
          titulo: 'Si no se abre, o se abre otra app',
          lineas: [
            'En SODEGE toca Copiar, al lado de la clave.',
            'En Google Authenticator toca el + y después "Ingresar clave de configuración".',
            'En el nombre de la cuenta escribe SODEGE, en la clave pega lo que copiaste, y agrégala.',
          ],
        },
      }
    : {
        titulo: 'Escanea el cuadro de puntos',
        lineas: [
          'En Google Authenticator toca el + y después "Escanear un código QR".',
          'Si pide permiso para usar la cámara, acéptalo. Apunta a la pantalla del computador y se agrega sola.',
        ],
      },
  {
    titulo: 'Busca los 6 números',
    lineas: ['En la app sale SODEGE con 6 números. Cambian cada 30 segundos: si están por cambiar, espera los nuevos.'],
    numeros: true,
  },
  {
    titulo: 'Escríbelos en SODEGE y toca Activar',
    lineas: desde.value === 'celular' ? ['Vuelve a SODEGE sin cerrarlo: sigue donde lo dejaste.'] : ['En la casilla que está debajo del cuadro de puntos.'],
  },
  {
    titulo: 'Guarda los códigos de respaldo',
    lineas: ['Salen 8 códigos una sola vez. Anótalos en un papel y guárdalo en tu casa: con uno de ellos entras si pierdes el celular. Marca "Ya los guardé" y toca Terminar.'],
  },
])

const PROBLEMAS = [
  ['Dice que el código no es', 'Espera a que salgan números nuevos y escríbelos rápido. Si sigue igual, en los ajustes del celular pon la fecha y la hora en automático.'],
  ['Me demoré y ya no sirve', 'Tienes 20 minutos para terminar. Si se pasaron, borra SODEGE de la app de códigos y empieza de nuevo desde Activar.'],
  ['Perdí el celular', 'Al entrar toca "No tengo el celular" y usa uno de los códigos de respaldo. Si tampoco los tienes, otro super admin te lo quita en Trabajadores.'],
]

const tecla = (e) => { if (e.key === 'Escape') { e.stopPropagation(); abierta.value = false } }
watch(abierta, (si) => {
  window[si ? 'addEventListener' : 'removeEventListener']('keydown', tecla, true)
  if (si) nextTick(() => cerrar.value?.focus())
})
onUnmounted(() => window.removeEventListener('keydown', tecla, true))
</script>

<template>
  <button type="button" @click="abierta = true"
    class="w-full flex items-center justify-center gap-1.5 py-2.5 rounded-lg border border-blue-300 text-sm font-semibold text-blue-600">
    <QuestionMarkCircleIcon class="w-5 h-5" /> ¿Cómo lo hago?
  </button>

  <Teleport to="body">
    <!-- Encima de la hoja de activar (z-170) y debajo de confirmar (z-180). -->
    <div v-if="abierta" class="fixed inset-0 z-[175] bg-black/40 flex items-end sm:items-center justify-center" @click.self="abierta = false">
      <div role="dialog" aria-modal="true" aria-labelledby="como-se-activa"
        class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[92vh] flex flex-col">
        <div class="flex items-center gap-3 px-5 pt-4 pb-3 border-b border-gray-100">
          <h3 id="como-se-activa" class="flex-1 text-base font-bold text-gray-800">Cómo activar el código</h3>
          <button ref="cerrar" type="button" @click="abierta = false" aria-label="Cerrar" class="p-2 -mr-2 text-gray-500"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div class="overflow-y-auto px-5 py-4 space-y-5">
          <div class="space-y-1.5">
            <p class="text-sm text-gray-600">Necesitas tu celular a la mano. ¿Dónde tienes abierto SODEGE?</p>
            <div class="bg-gray-100 rounded-xl p-1 flex">
              <button v-for="[clave, nombre] in [['celular', 'En el celular'], ['computador', 'En el computador']]" :key="clave" type="button"
                @click="desde = clave" :aria-pressed="desde === clave"
                :class="['flex-1 py-2 rounded-lg text-sm font-semibold', desde === clave ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">{{ nombre }}</button>
            </div>
          </div>

          <ol class="space-y-5">
            <li v-for="(p, i) in pasos" :key="i" class="flex gap-3">
              <span class="w-7 h-7 rounded-full bg-blue-600 text-white text-sm font-bold flex items-center justify-center shrink-0">{{ i + 1 }}</span>
              <div class="min-w-0 flex-1 space-y-1.5 pt-0.5">
                <p class="text-base font-semibold text-gray-800">{{ p.titulo }}</p>
                <p v-for="l in p.lineas" :key="l" class="text-sm text-gray-600">{{ l }}</p>
                <a v-if="p.descargar" :href="TIENDA.enlace" target="_blank" rel="noopener noreferrer"
                  class="block text-center py-2.5 rounded-lg border border-blue-300 text-sm font-semibold text-blue-600">Abrir en la {{ TIENDA.nombre }}</a>
                <div v-if="p.numeros" aria-hidden="true" class="rounded-lg border border-gray-200 px-3 py-2">
                  <p class="text-xs text-gray-500">Se ve más o menos así: SODEGE</p>
                  <p class="text-2xl font-semibold tracking-widest text-blue-600">123 456</p>
                </div>
                <div v-if="p.aparte" class="rounded-lg bg-gray-100 px-3 py-2.5 space-y-1">
                  <p class="text-sm font-semibold text-gray-800">{{ p.aparte.titulo }}</p>
                  <p v-for="l in p.aparte.lineas" :key="l" class="text-sm text-gray-600">{{ l }}</p>
                </div>
              </div>
            </li>
          </ol>

          <p class="text-sm text-gray-600 border-t border-gray-100 pt-4">
            Listo. Desde ahí, al entrar escribes tu contraseña y los 6 números que muestre la app en ese momento. En un aparato de confianza se piden cada 30 días.
          </p>

          <div class="space-y-3">
            <p class="text-base font-semibold text-gray-800">Si algo no sale</p>
            <div v-for="[que, como] in PROBLEMAS" :key="que">
              <p class="text-sm font-semibold text-gray-800">{{ que }}</p>
              <p class="text-sm text-gray-600">{{ como }}</p>
            </div>
          </div>
        </div>

        <div class="px-5 py-3 border-t border-gray-100">
          <button type="button" @click="abierta = false" class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold">Entendido</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
