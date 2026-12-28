<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useRouter } from 'vue-router'
import { createUsuario } from '@/api/usuarios'
import { getTiendas } from '@/api/ordenes'
import { getRoles } from '@/api/roles'
import { useToast } from '@/composables/useToast'
import ListaDeModulos from '@/components/usuarios/ListaDeModulos.vue'
import { CAMPOS_DE_MODULOS, modulosDeArranque, modulosParaGuardar } from '@/utils/modulosDeVenta'

const router = useRouter()
const toast  = useToast()

const tiendas  = ref([])
const roles    = ref([])
const submitting = ref(false)
const error = ref('')

const form = ref({
  nombre: '',
  // Trabajador de fábrica: no entra al programa, así que no lleva correo,
  // contraseña, tienda ni permisos. Solo sus datos y su oficio, para que
  // aparezca en Nómina.
  no_usa_programa: false,
  cedula: '',
  apto_comisiones: false,
  apto_compartir_ventas: false,
  apto_produccion: false,
  email: '',
  // Le llega un correo y entra con su Google o pone su contraseña; o se la pone quien lo crea.
  invitar: true,
  password: '',
  password_confirmation: '',
  rol_id: '',
  independiente: false,
  notif_asignar_fecha: true,
  notif_stock: false,
  // Responder por herramientas vale también para quien no usa el programa.
  lleva_encargos: false,
  // Los módulos arrancan apagados y se prenden los del rol (ver el watch).
  ...Object.fromEntries(CAMPOS_DE_MODULOS.map(c => [c, false])),
  tienda_default_id: '',
})

const errores = ref({})

const mostrarPass    = ref(false)
const mostrarConfirm = ref(false)

// Arquetipo del rol elegido: el comportamiento de fondo (vendedor, supervisor,
// conductor, taller, despachador) que determina qué campos aplican — el rol
// en sí puede ser cualquier nombre que la empresa haya inventado.
const rolSeleccionado = computed(() => roles.value.find(r => r.id === form.value.rol_id))
const arquetipo = computed(() => rolSeleccionado.value?.arquetipo ?? '')
// Al escoger el rol, los módulos arrancan con los suyos y lo demás apagado:
// así nadie queda con algo marcado de un rol que se miró antes.
watch(rolSeleccionado, (r) => Object.assign(
  form.value,
  Object.fromEntries(CAMPOS_DE_MODULOS.map(c => [c, false])),
  modulosDeArranque(r),
))
// Vendedores y supervisores ya venden y comparten: las marcas de "apto" son
// para los demás (conductor, taller…).
const esDeVentas = computed(() => ['vendedor', 'supervisor'].includes(arquetipo.value))
// Al volverlo apto para ventas se le abren Nueva orden y Órdenes (se pueden quitar).
function alPrenderAptoVentas() {
  if (!form.value.apto_comisiones || form.value.no_usa_programa) return
  form.value.acceso_nueva_orden = true
  form.value.acceso_ordenes = true
}

const arquetiposSinTienda = ['conductor', 'despachador', 'taller']
// Un independiente no pertenece a ninguna tienda: vende por su cuenta y saca
// producto de las que haya, así que tampoco elige una.
const puedeSerIndependiente = computed(() => ['vendedor', 'supervisor'].includes(arquetipo.value))
const esIndependiente = computed(() => puedeSerIndependiente.value && form.value.independiente)
// El selector se muestra para cualquiera que no tenga la tienda oculta por
// completo (conductor, taller, despachador...) ni sea independiente.
const mostrarTienda = computed(() =>
  !arquetiposSinTienda.includes(arquetipo.value) && !esIndependiente.value
)
// Pero solo es obligatorio elegir una si el arquetipo es vendedor: los demás
// (incluido supervisor, donde varios son jefes sin tienda) no la necesitan.
const requiereTienda = computed(() => mostrarTienda.value && arquetipo.value === 'vendedor')

function errMsg(e) {
  if (!e) return ''
  return Array.isArray(e) ? e[0] : e
}

onMounted(async () => {
  getTiendas().then(({ data }) => { tiendas.value = data }).catch(() => {})
  try {
    const { data } = await getRoles()
    roles.value = data
    // Vendedor sigue siendo el rol por defecto de este formulario.
    form.value.rol_id = data.find(r => r.clave === 'vendedor')?.id ?? data[0]?.id ?? ''
  } catch {}
})

function validar() {
  errores.value = {}
  if (!form.value.nombre.trim()) errores.value.nombre = 'El nombre es obligatorio'

  // Al de fábrica no se le piden credenciales ni tienda: no entra al programa.
  if (!form.value.no_usa_programa) {
    if (!form.value.email.trim()) errores.value.email = 'El email es obligatorio'
    else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.value.email)) errores.value.email = 'Email inválido'
    if (!form.value.invitar && !form.value.password) errores.value.password = 'La contraseña es obligatoria'
    else if (!form.value.invitar && form.value.password.length < 8) errores.value.password = 'Mínimo 8 caracteres'
    if (!form.value.invitar && form.value.password !== form.value.password_confirmation) errores.value.password_confirmation = 'Las contraseñas no coinciden'
    if (requiereTienda.value && !form.value.tienda_default_id) errores.value.tienda_default_id = 'Selecciona una tienda'
  }
  return Object.keys(errores.value).length === 0
}

async function submit() {
  error.value = ''
  if (!validar()) return

  submitting.value = true
  try {
    const { data } = await createUsuario({
      nombre: form.value.nombre.trim(),
      cedula: form.value.cedula.trim() || null,
      no_usa_programa: form.value.no_usa_programa,
      // Quien no usa el programa va sin credenciales y no puede comisionar.
      email: form.value.no_usa_programa ? null : form.value.email.trim(),
      invitar: !form.value.no_usa_programa && form.value.invitar,
      password: form.value.no_usa_programa || form.value.invitar ? null : form.value.password,
      password_confirmation: form.value.no_usa_programa || form.value.invitar ? null : form.value.password_confirmation,
      apto_comisiones: !form.value.no_usa_programa && form.value.apto_comisiones,
      apto_compartir_ventas: !esDeVentas.value && !!form.value.apto_compartir_ventas,
      apto_produccion: form.value.no_usa_programa || form.value.apto_produccion,
      // Se le entregan herramientas: vale igual para el que no usa el programa.
      lleva_encargos: form.value.lleva_encargos,
      rol_id: form.value.rol_id,
      independiente: esIndependiente.value,
      notif_asignar_fecha: form.value.notif_asignar_fecha,
      notif_stock: arquetipo.value === 'supervisor' ? form.value.notif_stock : false,
      ...modulosParaGuardar(form.value, { arquetipo: arquetipo.value }),
      tienda_default_id: mostrarTienda.value ? (form.value.tienda_default_id || null) : null,
    })
    if (data?.invitacion_fallo) toast.error(data.invitacion_fallo)
    else if (data?.invitacion) toast.success(`Invitación enviada a ${data.invitacion.correo}.`)
    router.push({ name: 'usuarios' })
  } catch (e) {
    const data = e.response?.data
    if (data?.errors) {
      errores.value = data.errors
    } else {
      error.value = data?.message ?? 'Error al crear el usuario'
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="p-4 pantalla-media space-y-4 pb-8">
    <!-- Header -->
    <div class="flex items-center gap-3">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800 flex-1">Crear usuario</h2>
    </div>

    <!-- Formulario -->
    <form @submit.prevent="submit" class="space-y-4">
      <!-- No usa el programa: define casi todo lo que sigue -->
      <div class="flex items-start gap-3 bg-amber-50 border border-amber-200 rounded-lg p-3">
        <input
          id="no_usa_programa"
          type="checkbox"
          v-model="form.no_usa_programa"
          class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
        />
        <div>
          <label for="no_usa_programa" class="text-sm font-medium text-gray-700 cursor-pointer">Este trabajador no usa el programa</label>
          <p class="text-xs text-gray-500 mt-0.5">
            Para la gente de fábrica (lijador, laquero, tapicero…). No lleva correo, contraseña, tienda ni
            permisos: solo sus datos y su oficio, y aparece solo en Nómina para pagarle.
          </p>
        </div>
      </div>

      <!-- Nombre -->
      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Nombre completo *</label>
        <input
          v-model="form.nombre"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          placeholder="Nombre del usuario"
          :class="{ 'border-red-400': errores.nombre }"
        />
        <p v-if="errores.nombre" class="text-xs text-red-600 mt-1">{{ errMsg(errores.nombre) }}</p>
      </div>

      <!-- Cédula -->
      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Cédula</label>
        <input
          v-numero="'documento'"
          v-model="form.cedula"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          placeholder="Opcional"
        />
      </div>

      <!-- Email -->
      <div v-show="!form.no_usa_programa">
        <label class="block text-sm font-medium text-gray-700 mb-1">Email *</label>
        <input
          v-model="form.email"
          type="email"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          placeholder="Su correo real, ej. nombre@gmail.com"
          :class="{ 'border-red-400': errores.email }"
        />
        <p v-if="errores.email" class="text-xs text-red-600 mt-1">{{ errMsg(errores.email) }}</p>
      </div>

      <!-- Cómo entra la primera vez -->
      <div v-show="!form.no_usa_programa" class="space-y-2">
        <div class="bg-gray-100 rounded-xl p-1 flex">
          <button v-for="o in [[true, 'Invitar por correo'], [false, 'Ponerle contraseña']]" :key="o[1]" type="button" @click="form.invitar = o[0]"
            :aria-pressed="form.invitar === o[0]"
            :class="['flex-1 py-2 rounded-lg text-sm font-semibold', form.invitar === o[0] ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">{{ o[1] }}</button>
        </div>
        <p v-if="form.invitar" class="text-xs text-gray-500">Le llega un correo: entra con su cuenta de Google o crea su propia contraseña. Tú no la sabes.</p>
      </div>

      <!-- Contraseña -->
      <div v-show="!form.no_usa_programa && !form.invitar" class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Contraseña *</label>
          <div class="relative">
            <input
              v-model="form.password"
              :type="mostrarPass ? 'text' : 'password'"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 pr-10 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              placeholder="Mín. 8 caracteres"
              :class="{ 'border-red-400': errores.password }"
            />
            <button
              type="button"
              @click="mostrarPass = !mostrarPass"
              class="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-gray-600"
              tabindex="-1"
            >
              <svg v-if="mostrarPass" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21" />
              </svg>
              <svg v-else xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
            </button>
          </div>
          <p v-if="errores.password" class="text-xs text-red-600 mt-1">{{ errMsg(errores.password) }}</p>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Confirmar *</label>
          <div class="relative">
            <input
              v-model="form.password_confirmation"
              :type="mostrarConfirm ? 'text' : 'password'"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 pr-10 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              placeholder="Repetir contraseña"
              :class="{ 'border-red-400': errores.password_confirmation }"
            />
            <button
              type="button"
              @click="mostrarConfirm = !mostrarConfirm"
              class="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-gray-600"
              tabindex="-1"
            >
              <svg v-if="mostrarConfirm" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21" />
              </svg>
              <svg v-else xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
            </button>
          </div>
          <p v-if="errores.password_confirmation" class="text-xs text-red-600 mt-1">{{ errMsg(errores.password_confirmation) }}</p>
        </div>
      </div>

      <!-- Rol -->
      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Rol *</label>
        <select
          v-model="form.rol_id"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.nombre }}</option>
        </select>
      </div>

      <!-- Apto para ventas. Quien no usa el programa no hace ventas. -->
      <div v-if="!form.no_usa_programa" class="flex items-start gap-3 py-2">
        <input
          id="apto_comisiones"
          type="checkbox"
          v-model="form.apto_comisiones"
          @change="alPrenderAptoVentas"
          class="mt-0.5 rounded border-gray-300 text-green-600 focus:ring-green-500"
        />
        <div>
          <label for="apto_comisiones" class="text-sm font-medium text-gray-700 cursor-pointer">Apto para ventas</label>
          <p class="text-xs text-gray-500 mt-0.5">
            Marca que esta persona hace ventas y por lo tanto le corresponde bonificación.
            <template v-if="!esDeVentas">Puede quedar como el vendedor de una orden. Al prenderlo se le abren Nueva orden y Órdenes.</template>
          </p>
        </div>
      </div>

      <!-- Quien no es de ventas pero ayuda a cerrar alguna (un conductor). -->
      <div v-if="!esDeVentas" class="flex items-start gap-3 py-2">
        <input
          id="apto_compartir_ventas"
          type="checkbox"
          v-model="form.apto_compartir_ventas"
          class="mt-0.5 rounded border-gray-300 text-green-600 focus:ring-green-500"
        />
        <div>
          <label for="apto_compartir_ventas" class="text-sm font-medium text-gray-700 cursor-pointer">Apto para compartir ventas</label>
          <p class="text-xs text-gray-500 mt-0.5">
            Sale de co-vendedor en Nueva orden y Editar orden. No es de una tienda: cobra su bonificación
            sobre su mitad y esa mitad no suma a ninguna meta.
          </p>
        </div>
      </div>


      <!-- Apto para producción. La fábrica lo trae puesto: es el taller. -->
      <div class="flex items-start gap-3 py-2">
        <input
          id="apto_produccion"
          type="checkbox"
          :checked="form.no_usa_programa || form.apto_produccion"
          :disabled="form.no_usa_programa"
          @change="form.apto_produccion = $event.target.checked"
          class="mt-0.5 rounded border-gray-300 text-orange-600 focus:ring-orange-500 disabled:opacity-60"
        />
        <div>
          <label for="apto_produccion" class="text-sm font-medium text-gray-700 cursor-pointer">Apto para producción</label>
          <p class="text-xs text-gray-500 mt-0.5">
            <template v-if="form.no_usa_programa">
              Quien no usa el programa es del taller, así que va marcado siempre.
              Aparecerá al anotar quién hizo un paso.
            </template>
            <template v-else>
              Sale en las listas de producción: para ponerlo de encargado de un proceso
              y para anotarlo como que hizo un paso. Sin esto no aparece, y así esas
              listas no se llenan de gente que nunca pisa el taller.
            </template>
          </p>
        </div>
      </div>

      <!-- Encargos. Va antes del bloque del programa a propósito: el de los
           dos taladros suele ser justo el que no entra a la app. -->
      <div class="flex items-start gap-3 py-2 px-3 bg-teal-50 border border-teal-200 rounded-xl">
        <input
          id="lleva_encargos"
          type="checkbox"
          v-model="form.lleva_encargos"
          class="mt-0.5 rounded border-gray-300 text-teal-600 focus:ring-teal-500"
        />
        <div>
          <label for="lleva_encargos" class="text-sm font-medium text-gray-800 cursor-pointer">Responde por herramientas o equipos</label>
          <p class="text-xs text-gray-600 mt-0.5">
            Prende el módulo de <strong>Encargos</strong> para esta persona: se le anota qué se le
            entregó (portátil, taladros, martillo…) y cada cierto tiempo se le pasa revista para
            marcar qué está bien, qué se dañó y qué se perdió.
          </p>
        </div>
      </div>

      <!-- Todo lo que sigue es del programa: no aplica a la gente de fábrica -->
      <template v-if="!form.no_usa_programa">

      <!-- Vendedor independiente -->
      <div v-if="puedeSerIndependiente" class="flex items-start gap-3 py-2 px-3 bg-amber-50 border border-amber-200 rounded-xl">
        <input
          id="independiente"
          type="checkbox"
          v-model="form.independiente"
          class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
        />
        <div>
          <label for="independiente" class="text-sm font-medium text-gray-800 cursor-pointer">Vendedor independiente</label>
          <p class="text-xs text-gray-600 mt-0.5">
            Trabaja por su cuenta: <strong>no pertenece a ninguna tienda</strong>. Saca producto de las que
            haya, pero su plata no entra a la caja de ninguna — lleva su propia caja y aparece con su nombre
            en las estadísticas. Sus ventas sí suman al total de la empresa.
          </p>
        </div>
      </div>

      <!-- Tienda -->
      <div v-if="mostrarTienda">
        <label class="block text-sm font-medium text-gray-700 mb-1">Tienda predeterminada{{ requiereTienda ? ' *' : '' }}</label>
        <select
          v-model="form.tienda_default_id"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          :class="{ 'border-red-400': errores.tienda_default_id }"
        >
          <option value="">{{ arquetipo === 'supervisor' ? 'Sin tienda (jefe)' : 'Seleccionar tienda...' }}</option>
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
        </select>
        <p v-if="errores.tienda_default_id" class="text-xs text-red-600 mt-1">{{ errMsg(errores.tienda_default_id) }}</p>
        <p v-else-if="arquetipo === 'supervisor'" class="text-xs text-gray-500 mt-1">
          Déjalo en "Sin tienda" si es un jefe que no pertenece a ninguna en particular — no le tocará el reparto de bonificaciones de ninguna tienda.
        </p>
      </div>
      <p v-else-if="esIndependiente" class="text-xs text-gray-500 bg-gray-50 rounded-lg px-3 py-2">
        No se elige tienda: al ser independiente no pertenece a ninguna.
      </p>

      <!-- Opciones solo para supervisores -->
      <template v-if="arquetipo === 'supervisor'">
        <div class="flex items-start gap-3 py-2">
          <input
            id="notif_asignar_fecha"
            type="checkbox"
            v-model="form.notif_asignar_fecha"
            class="mt-0.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500"
          />
          <div>
            <label for="notif_asignar_fecha" class="text-sm font-medium text-gray-700 cursor-pointer">Recibe notificaciones de asignación de fecha</label>
            <p class="text-xs text-gray-500 mt-0.5">Recibirá una alerta cada vez que se cree una orden nueva para asignarle la fecha de entrega.</p>
          </div>
        </div>
        <div class="flex items-start gap-3 py-2">
          <input
            id="notif_stock"
            type="checkbox"
            v-model="form.notif_stock"
            class="mt-0.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500"
          />
          <div>
            <label for="notif_stock" class="text-sm font-medium text-gray-700 cursor-pointer">Recibe avisos de producto agotado</label>
            <p class="text-xs text-gray-500 mt-0.5">Para quien surte: le llega cuando se vende la última unidad de un producto en una tienda, para saber qué mandar.</p>
          </div>
        </div>
      </template>

      <ListaDeModulos :form="form" :rol="rolSeleccionado" :sin-tienda="!esIndependiente && (!mostrarTienda || !form.tienda_default_id)" />

      </template>

      <p v-if="form.no_usa_programa" class="text-xs text-gray-500 bg-gray-50 rounded-lg px-3 py-2">
        Al no usar el programa no lleva tienda ni permisos. Su sueldo y cada cuánto se le paga
        se le asignan desde <span class="font-semibold">Nómina</span>, donde va a aparecer solo.
      </p>

      <!-- Error general -->
      <p v-if="error" class="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ error }}</p>

      <!-- Submit -->
      <button
        type="submit"
        :disabled="submitting"
        class="w-full bg-blue-600 text-white rounded-lg py-3 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
      >
        {{ submitting ? 'Creando...' : 'Crear usuario' }}
      </button>
    </form>
  </div>
</template>
