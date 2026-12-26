<script setup>
/**
 * Gestión → Ajustes: interruptores que cambian cómo trabaja el sistema.
 *
 * El primero lo pidió el dueño (2026-10-16): poder dejar de calificar a los
 * trabajadores del taller cada vez que una pieza pasa de un paso a otro. El
 * servidor lo respeta aunque una pantalla vieja mande las estrellas.
 */
import { ref, onMounted } from 'vue'
import { useToast } from '@/composables/useToast'
import { getAjustesSistema, guardarAjustesSistema } from '@/api/ajustes'
import AppSpinner from '@/components/common/AppSpinner.vue'
import HorarioAtencionPanel from './HorarioAtencionPanel.vue'
import ListaEmbudoPanel from './ListaEmbudoPanel.vue'
import ListasFabricacionPanel from './ListasFabricacionPanel.vue'
import PlantillasTallerPanel from './PlantillasTallerPanel.vue'
import CapacidadTallerPanel from './CapacidadTallerPanel.vue'
import { WrenchScrewdriverIcon, DocumentCheckIcon, BellAlertIcon, SwatchIcon, BanknotesIcon } from '@heroicons/vue/24/outline'
import { useAjustesSistema } from '@/utils/ajustesSistema'

const toast = useToast()

// La declaración de diseños especiales (dueño, 2026-10-21): en lo que se
// fabrica fuera del catálogo, seguro; en lo personalizado, "que sea activable".
const declaracion = [
  {
    clave: 'declaracion_disenos_especiales',
    titulo: 'Pedirla en los diseños especiales',
    ayuda: 'Lo que no está en el catálogo y se fabrica desde cero. El vendedor llena la ficha del mueble (madera, tela, relleno, pintura, medidas y tipo) y sube los bocetos; el cliente la aprueba producto por producto y la firma con el anexo.',
  },
  {
    clave: 'declaracion_personalizados',
    titulo: 'Pedirla también en los personalizados',
    ayuda: 'Un producto del catálogo al que se le cambian detalles (otra medida, otro acabado). Igual que arriba: ficha, bocetos y la firma del cliente.',
  },
]

const ajustes   = ref(null)
const cargando  = ref(true)
const guardando = ref('')

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getAjustesSistema()
    ajustes.value = data
    topeRebaja.value = data.tope_rebaja_consulta ?? 5
  } catch {
    toast.error('No se pudieron cargar los ajustes.')
  } finally {
    cargando.value = false
  }
}

async function cambiar(clave) {
  if (guardando.value) return
  const nuevo = !ajustes.value[clave]
  guardando.value = clave
  try {
    const { data } = await guardarAjustesSistema({ [clave]: nuevo })
    ajustes.value = data
    // Las demás pantallas abiertas en esta sesión lo ven de una vez.
    useAjustesSistema().value = { ...useAjustesSistema().value, ...data }
    toast.success(nuevo ? 'Encendido.' : 'Apagado.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = ''
  }
}

// Con cuántos días de anticipación avisar que una pieza del taller se vence.
// Antes eran 3, 2 y 1 fijos y la campana se llenaba (dueño, 2026-11-03); de
// fábrica, solo el día antes.
const diasPosibles = [1, 2, 3]

async function cambiarDiaAviso(dia) {
  if (guardando.value) return
  const actuales = ajustes.value.avisar_entrega_dias_antes ?? []
  const nuevos = actuales.includes(dia) ? actuales.filter(d => d !== dia) : [...actuales, dia].sort()
  guardando.value = 'avisar_entrega_dias_antes'
  try {
    const { data } = await guardarAjustesSistema({ avisar_entrega_dias_antes: nuevos })
    ajustes.value = data
    toast.success('Guardado.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = ''
  }
}

// Hasta qué % baja solo el vendedor el precio de una consulta de costo.
const topeRebaja = ref('')

async function guardarTope() {
  const pct = Number(String(topeRebaja.value ?? '').replace(',', '.'))
  if (String(topeRebaja.value ?? '').trim() === '' || !(pct >= 0 && pct <= 100)) {
    toast.error('Escribe un porcentaje entre 0 y 100.')
    return
  }
  if (guardando.value) return
  guardando.value = 'tope_rebaja_consulta'
  try {
    const { data } = await guardarAjustesSistema({ tope_rebaja_consulta: pct })
    ajustes.value = data
    topeRebaja.value = data.tope_rebaja_consulta
    useAjustesSistema().value = { ...useAjustesSistema().value, ...data }
    toast.success('Guardado.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = ''
  }
}

// Trabajos de restauración: la lista entera se guarda de una vez.
const trabajoNuevo = ref('')

async function guardarTrabajos(lista, aviso) {
  if (guardando.value) return false
  guardando.value = 'trabajos_restauracion'
  try {
    const { data } = await guardarAjustesSistema({ trabajos_restauracion: lista })
    ajustes.value = data
    useAjustesSistema().value = { ...useAjustesSistema().value, trabajos_restauracion: data.trabajos_restauracion }
    toast.success(aviso)
    return true
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
    return false
  } finally {
    guardando.value = ''
  }
}

async function agregarTrabajo() {
  const t = trabajoNuevo.value.trim()
  if (!t) return
  const actuales = ajustes.value.trabajos_restauracion ?? []
  if (actuales.some(x => x.toLowerCase() === t.toLowerCase())) {
    toast.error('Ese trabajo ya está en la lista.')
    return
  }
  if (await guardarTrabajos([...actuales, t], 'Trabajo agregado.')) trabajoNuevo.value = ''
}

function quitarTrabajo(i) {
  const actuales = [...(ajustes.value.trabajos_restauracion ?? [])]
  actuales.splice(i, 1)
  guardarTrabajos(actuales, 'Trabajo quitado.')
}

onMounted(cargar)
</script>

<template>
  <div class="space-y-3">
    <div v-if="cargando" class="flex justify-center py-10"><AppSpinner /></div>

    <template v-else-if="ajustes">
      <!-- La única fuente del horario y los días especiales: lo leen
           Herramientas y los agentes de chat (usuario, 2026-12-09). -->
      <HorarioAtencionPanel :horario="ajustes.horario_atencion" @guardado="ajustes = $event" />

      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
          <WrenchScrewdriverIcon class="w-4 h-4 text-blue-600" />
          Producción
        </h3>

        <label class="flex items-start gap-2.5 cursor-pointer select-none">
          <button
            type="button" role="switch"
            :aria-checked="ajustes.calificar_trabajadores_taller"
            :disabled="guardando === 'calificar_trabajadores_taller'"
            @click="cambiar('calificar_trabajadores_taller')"
            :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0 mt-0.5 disabled:opacity-50',
              ajustes.calificar_trabajadores_taller ? 'bg-blue-600' : 'bg-gray-300']"
          >
            <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
              ajustes.calificar_trabajadores_taller ? 'translate-x-5' : 'translate-x-0.5']" />
          </button>
          <span class="text-sm text-gray-700">
            Calificar a los trabajadores al terminar un paso
            <span class="block text-xs text-gray-400 mt-0.5">
              Encendido: al pasar una pieza al siguiente paso se pide cuánto se demoró cada
              trabajador, sus estrellas y una opinión. Apagado: solo se dice quién lo hizo.
            </span>
            <span class="block text-xs text-gray-400 mt-1">
              No cambia ningún pago: la nómina y las bonificaciones no usan las estrellas.
              Las calificaciones ya guardadas se conservan.
            </span>
          </span>
        </label>
      </div>

      <!-- Caja del conductor (usuario, 2026-12-22): apagada de fábrica. "Ellos no se
           quedan con la plata, la pueden dar para la gasolina u otras cosas". -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
          <BanknotesIcon class="w-4 h-4 text-blue-600" />
          Caja
        </h3>
        <label class="flex items-start gap-2.5 cursor-pointer select-none">
          <button
            type="button" role="switch"
            :aria-checked="ajustes.caja_conductor"
            :disabled="guardando === 'caja_conductor'"
            @click="cambiar('caja_conductor')"
            :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0 mt-0.5 disabled:opacity-50',
              ajustes.caja_conductor ? 'bg-blue-600' : 'bg-gray-300']"
          >
            <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
              ajustes.caja_conductor ? 'translate-x-5' : 'translate-x-0.5']" />
          </button>
          <span class="text-sm text-gray-700">
            Caja del conductor
            <span class="block text-xs text-gray-400 mt-0.5">
              Apagado: el efectivo que se cobra al entregar no entra a ninguna caja (como siempre).
              Encendido: queda a cargo de quien lo cobró hasta que lo entrega en una tienda, y allá
              entra a la caja con "Recibir".
            </span>
            <span class="block text-xs text-gray-400 mt-1">
              Cuenta desde el día en que se prende: lo cobrado antes no queda a cargo de nadie.
            </span>
          </span>
        </label>
      </div>

      <!-- Dueño, 2026-11-06: la tela casi siempre la anotan en las notas, y
           hay importados (sillas Nube: cuero o tela) que no llevan tela. -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
          <SwatchIcon class="w-4 h-4 text-blue-600" />
          Ventas
        </h3>

        <label class="flex items-start gap-2.5 cursor-pointer select-none">
          <button
            type="button" role="switch"
            :aria-checked="ajustes.tela_por_definir"
            :disabled="guardando === 'tela_por_definir'"
            @click="cambiar('tela_por_definir')"
            :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0 mt-0.5 disabled:opacity-50',
              ajustes.tela_por_definir ? 'bg-blue-600' : 'bg-gray-300']"
          >
            <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
              ajustes.tela_por_definir ? 'translate-x-5' : 'translate-x-0.5']" />
          </button>
          <span class="text-sm text-gray-700">
            Pedir la tela de lo que se vende por la medida
            <span class="block text-xs text-gray-400 mt-0.5">
              Encendido: al vender del inventario de una tienda solo la medida o la opción
              ("1.40", "Cuero"), la orden queda con "Tela por definir", el botón "Definir tela"
              y no se despacha hasta escogerla. Apagado: se vende la medida sola y se despacha
              como cualquier producto; la tela, si hace falta, va en las notas.
            </span>
            <span class="block text-xs text-gray-400 mt-1">
              Al apagarlo, las órdenes que ya estaban esperando la tela también se pueden despachar.
            </span>
          </span>
        </label>

        <!-- Usuario, 2026-12-26: antes el vendedor lo bajaba hasta 99 % sin avisar. -->
        <form class="pt-3 border-t border-gray-100 space-y-2" @submit.prevent="guardarTope">
          <label for="tope-rebaja" class="block text-sm text-gray-700">
            Cuánto puede bajar solo el vendedor en una consulta de costo
            <span class="block text-xs text-gray-400 mt-0.5">
              Se cuenta sobre el precio que respondió fábrica. Más que eso lo pide con motivo y soporte, y lo
              aprueba un supervisor. En 0, toda rebaja necesita aprobación.
            </span>
          </label>
          <div class="flex items-center gap-2">
            <input id="tope-rebaja" v-model="topeRebaja" v-numero="'decimal'"
              class="w-20 rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500" />
            <span class="text-sm text-gray-500">%</span>
            <button type="submit" :disabled="guardando === 'tope_rebaja_consulta'"
              class="px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50">Guardar</button>
          </div>
        </form>
      </div>

      <!-- Los trabajos que se marcan al agregar una restauración en Nueva
           orden (dueño, 2026-11-12). Cambiar la lista no toca órdenes ya hechas. -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div>
          <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
            <WrenchScrewdriverIcon class="w-4 h-4 text-blue-600" />
            Trabajos de restauración
          </h3>
          <p class="text-xs text-gray-400 mt-0.5">
            Los que se marcan al agregar un mueble a restaurar en Nueva orden, cada uno con su cantidad.
            Cambiar la lista no cambia las órdenes que ya están hechas.
          </p>
        </div>

        <div class="flex flex-wrap gap-1.5">
          <span
            v-for="(t, i) in ajustes.trabajos_restauracion ?? []" :key="t"
            class="inline-flex items-center gap-1 pl-2.5 pr-1 py-1 rounded-full bg-gray-100 text-xs font-semibold text-gray-700"
          >
            {{ t }}
            <button
              type="button" :disabled="guardando === 'trabajos_restauracion'"
              @click="quitarTrabajo(i)"
              class="w-4 h-4 rounded-full text-gray-400 hover:text-red-500 disabled:opacity-50"
              :aria-label="`Quitar ${t}`"
            >×</button>
          </span>
          <p v-if="!(ajustes.trabajos_restauracion ?? []).length" class="text-xs text-gray-400">
            Sin trabajos: en la orden solo queda el espacio de notas.
          </p>
        </div>

        <form class="flex gap-2" @submit.prevent="agregarTrabajo">
          <input
            v-model="trabajoNuevo" maxlength="60" placeholder="Nuevo trabajo (ej: Cambio de cojinería)"
            class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <button
            type="submit" :disabled="!trabajoNuevo.trim() || guardando === 'trabajos_restauracion'"
            class="px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50"
          >Agregar</button>
        </form>
      </div>

      <!-- Embudo comercial (usuario, 2026-12-23): las dos listas que dicen
           Reportes → Tablero de dónde llegan los clientes y por qué se pierden. -->
      <ListaEmbudoPanel
        clave="origenes_cliente" titulo="Cómo nos conoció el cliente"
        explicacion="Se pregunta al crear un cliente nuevo (Nueva orden y Clientes). Cambiar la lista no toca los clientes que ya están."
        ejemplo="Nuevo origen (ej: Feria del mueble)"
        :lista="ajustes.origenes_cliente ?? []" @guardado="ajustes = $event"
      />
      <ListaEmbudoPanel
        clave="motivos_perdida" titulo="Por qué se pierde una cotización"
        explicacion="Se escoge al marcar una cotización como perdida. Cambiar la lista no toca las que ya se marcaron."
        ejemplo="Nuevo motivo (ej: Se demoró la respuesta)"
        :lista="ajustes.motivos_perdida ?? []" @guardado="ajustes = $event"
      />

      <!-- Lo que se escoge en Nueva orden para lo personalizado y los diseños
           nuevos (usuario, 2026-12-12). -->
      <ListasFabricacionPanel :mapa="ajustes.opciones_fabricacion ?? {}" @guardado="ajustes = $event" />
      <PlantillasTallerPanel :mapa="ajustes.plantillas_taller ?? {}" @guardado="ajustes = $event" />
      <CapacidadTallerPanel />

      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div>
          <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
            <BellAlertIcon class="w-4 h-4 text-blue-600" />
            Aviso de entrega próxima
          </h3>
          <p class="text-xs text-gray-400 mt-0.5">
            Cuántos días antes de la fecha prometida se avisa que una pieza del taller se vence.
            Le llega a los supervisores y al vendedor de la orden. El aviso "Entrega hoy" sale siempre.
          </p>
        </div>

        <div class="flex flex-wrap gap-2">
          <button
            v-for="dia in diasPosibles" :key="dia"
            type="button"
            :aria-pressed="(ajustes.avisar_entrega_dias_antes ?? []).includes(dia)"
            :disabled="guardando === 'avisar_entrega_dias_antes'"
            @click="cambiarDiaAviso(dia)"
            :class="['px-3 py-1.5 rounded-full text-xs font-semibold transition-colors disabled:opacity-50',
              (ajustes.avisar_entrega_dias_antes ?? []).includes(dia)
                ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
          >
            {{ dia === 1 ? '1 día antes' : `${dia} días antes` }}
          </button>
        </div>
        <p v-if="!(ajustes.avisar_entrega_dias_antes ?? []).length" class="text-xs text-amber-600">
          Sin días escogidos no se avisa con anticipación, solo el mismo día.
        </p>
        <p class="text-xs text-gray-400">
          Para que a una persona no le lleguen, se apaga "Próximos a entregar" en Trabajadores → su ficha → Notificaciones.
        </p>
      </div>

      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div>
          <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
            <DocumentCheckIcon class="w-4 h-4 text-blue-600" />
            Declaración de diseños especiales
          </h3>
          <p class="text-xs text-gray-400 mt-0.5">
            Se pide donde se pide el anexo de garantías. En la tienda también vale la foto del papel firmado.
            El texto se cambia en Documentos.
          </p>
        </div>

        <label v-for="d in declaracion" :key="d.clave" class="flex items-start gap-2.5 cursor-pointer select-none">
          <button
            type="button" role="switch"
            :aria-checked="ajustes[d.clave]"
            :disabled="guardando === d.clave"
            @click="cambiar(d.clave)"
            :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0 mt-0.5 disabled:opacity-50',
              ajustes[d.clave] ? 'bg-blue-600' : 'bg-gray-300']"
          >
            <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
              ajustes[d.clave] ? 'translate-x-5' : 'translate-x-0.5']" />
          </button>
          <span class="text-sm text-gray-700">
            {{ d.titulo }}
            <span class="block text-xs text-gray-400 mt-0.5">{{ d.ayuda }}</span>
          </span>
        </label>
      </div>
    </template>
  </div>
</template>
