<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useRoute, useRouter } from 'vue-router'
import {
  MapPinIcon,
  CalendarIcon,
  CheckCircleIcon,
  XCircleIcon,
  KeyIcon,
  PencilIcon,
  BanknotesIcon,
  DevicePhoneMobileIcon,
  IdentificationIcon,
  PhoneIcon,
} from '@heroicons/vue/24/outline'
import { getUsuario, toggleActivo, resetPassword, updateUsuario } from '@/api/usuarios'
import { quitarSegundoPasoA } from '@/api/segundoPaso'
import ListaDeModulos from '@/components/usuarios/ListaDeModulos.vue'
import { CAMPOS_DE_MODULOS, modulosDeArranque, modulosDelRol, modulosParaGuardar } from '@/utils/modulosDeVenta'
import { useAuthStore } from '@/stores/auth'
import { getTiendas } from '@/api/ordenes'
import { getRoles } from '@/api/roles'
import EmptyState from '@/components/common/EmptyState.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import NotificacionesTrabajador from '@/components/usuarios/NotificacionesTrabajador.vue'
import InvitarCorreo from '@/components/usuarios/InvitarCorreo.vue'
import ReemplazosTrabajador from '@/components/usuarios/ReemplazosTrabajador.vue'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'

const route = useRoute()
const toast = useToast()
const router = useRouter()

const usuario = ref(null)
const loading = ref(true)
const error = ref('')
const showResetModal = ref(false)
const showEditModal = ref(false)
const actionLoading = ref(false)
const actionError = ref('')
const tiendas = ref([])
const roles = ref([])
const editLoading = ref(false)

// Reset password
const nuevaPassword = ref('')
const confirmacionPassword = ref('')

// Edit form
const editForm = ref({
  nombre: '', cedula: '', telefono: '', email: '', rol_id: '', independiente: false,
  ...Object.fromEntries(CAMPOS_DE_MODULOS.map(c => [c, false])),
  lleva_encargos: false, tienda_default_id: '',
  apto_comisiones: false, apto_compartir_ventas: false, apto_produccion: false,
  no_usa_programa: false, password: '', password_confirmation: '',
})
const arquetiposSinTienda = ['conductor', 'despachador', 'taller']

// Arquetipo del rol elegido en el formulario de edición.
const editArquetipo = computed(() => roles.value.find(r => r.id === editForm.value.rol_id)?.arquetipo ?? '')
// Vendedores y supervisores ya venden y comparten: las dos marcas de "apto"
// son para los demás (conductor, taller…).
const esDeVentas = computed(() => ['vendedor', 'supervisor'].includes(editArquetipo.value))
// Al volverlo apto para ventas se le abren Nueva orden y Órdenes (usuario,
// 2026-11-25); se pueden quitar a mano. Va en el clic, no en un watch: al
// abrir la ficha no debe tocar los módulos de nadie.
function alPrenderAptoVentas() {
  if (!editForm.value.apto_comisiones || editForm.value.no_usa_programa) return
  editForm.value.acceso_nueva_orden = true
  editForm.value.acceso_ordenes = true
}

// Los módulos: lo que trae el rol escogido y lo que a esta persona se le
// agregó o quitó encima (el servidor guarda solo la diferencia).
const authStore = useAuthStore()
const editRol = computed(() => roles.value.find(r => r.id === editForm.value.rol_id))
// Al cambiar de rol, o al darle entrada al programa a quien no lo usaba, los
// módulos siguen al rol con los ajustes que la persona ya tenía. Si vuelve al
// rol de antes, queda como estaba.
watch(() => [editForm.value.rol_id, editForm.value.no_usa_programa], ([rol, noUsa], [rolAntes, noUsaAntes]) => {
  if (!showEditModal.value || !usuario.value || (rol === rolAntes && noUsa === noUsaAntes) || noUsa) return
  if (rol === usuario.value.rol_id && !usuario.value.no_usa_programa) {
    for (const c of CAMPOS_DE_MODULOS) editForm.value[c] = !!usuario.value[c]
    return
  }
  Object.assign(editForm.value, modulosDeArranque(editRol.value, usuario.value.modulos_ajustados ?? {}))
  // Quien deja de ser supervisor no se lleva puesto lo más delicado, salvo que
  // el rol nuevo lo traiga: si lo necesita, se le vuelve a prender aquí mismo.
  if (editArquetipo.value !== 'supervisor') {
    for (const c of ['acceso_comisiones', 'acceso_despacho', 'acceso_nomina', 'acceso_finanzas']) {
      if (!modulosDelRol(editRol.value).includes(c)) editForm.value[c] = false
    }
  }
})

// Vende por su cuenta: un vendedor, o un supervisor que además vende (misma
// regla que el backend, Usuario::puedeSerIndependiente).
const editPuedeSerIndependiente = computed(() => ['vendedor', 'supervisor'].includes(editArquetipo.value))
const editEsIndependiente = computed(() => editPuedeSerIndependiente.value && editForm.value.independiente)
// El selector se muestra para cualquiera que no la tenga oculta por completo.
const editMostrarTienda = computed(() =>
  !arquetiposSinTienda.includes(editArquetipo.value) && !editEsIndependiente.value
)
// Pero solo es obligatorio elegir una si el arquetipo es vendedor: los demás
// (incluido supervisor, donde varios son jefes sin tienda) no la necesitan.
const editRequiereTienda = computed(() => editMostrarTienda.value && editArquetipo.value === 'vendedor')

// Se le está dando cuenta a quien no usaba el programa: pone su contraseña al aceptar.
const estrenaCuenta = computed(() => !!usuario.value?.no_usa_programa && !editForm.value.no_usa_programa)
const seInvita = computed(() => estrenaCuenta.value && editForm.value.invitar)

const rolLabel = computed(() => usuario.value?.rol_nombre ?? 'Vendedor')

async function cargarUsuario() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await getUsuario(route.params.id)
    usuario.value = data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudo cargar el usuario.'
  } finally {
    loading.value = false
  }
}

async function toggleEstado() {
  actionLoading.value = true
  actionError.value = ''
  try {
    await toggleActivo(usuario.value.id)
    await cargarUsuario()
  } catch (e) {
    actionError.value = e.response?.data?.message ?? 'Error al cambiar el estado.'
  } finally {
    actionLoading.value = false
  }
}

function openResetModal() {
  nuevaPassword.value = ''
  confirmacionPassword.value = ''
  actionError.value = ''
  showResetModal.value = true
}

async function doResetPassword() {
  actionError.value = ''
  if (!nuevaPassword.value || nuevaPassword.value.length < 8) {
    actionError.value = 'La contraseña debe tener al menos 8 caracteres.'
    return
  }
  if (nuevaPassword.value !== confirmacionPassword.value) {
    actionError.value = 'Las contraseñas no coinciden.'
    return
  }

  actionLoading.value = true
  try {
    await resetPassword(usuario.value.id, nuevaPassword.value)
    showResetModal.value = false
    actionError.value = ''
  } catch (e) {
    actionError.value = e.response?.data?.message ?? 'Error al resetear la contraseña.'
  } finally {
    actionLoading.value = false
  }
}

async function quitarCodigo() {
  const u = usuario.value
  const despues = u.dos_pasos_obligatorio ? ' Al entrar tendrá que activarlo de nuevo.' : ''
  if (!await confirmar(`¿Quitarle el código para entrar a ${u.nombre}? Es para cuando perdió el celular y los códigos de respaldo: confirma primero que sí es esa persona quien lo pide. Se cierran sus sesiones.${despues}`, { boton: 'Quitar código', tono: 'peligro' })) return
  try {
    const { data } = await quitarSegundoPasoA(u.id)
    u.dos_pasos = false
    toast.success(data.message)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo quitar. Intenta de nuevo.')
  }
}

function openEditModal() {
  editForm.value = {
    nombre: usuario.value.nombre,
    cedula: usuario.value.cedula ?? '',
    telefono: usuario.value.telefono ?? '',
    email: usuario.value.email,
    rol_id: usuario.value.rol_id,
    independiente: usuario.value.independiente ?? false,
    ...Object.fromEntries(CAMPOS_DE_MODULOS.map(c => [c, usuario.value[c] ?? false])),
    lleva_encargos: usuario.value.lleva_encargos ?? false,
    apto_comisiones: usuario.value.apto_comisiones ?? false,
    apto_compartir_ventas: usuario.value.apto_compartir_ventas ?? false,
    apto_produccion: usuario.value.apto_produccion ?? false,
    no_usa_programa: usuario.value.no_usa_programa ?? false,
    es_super_admin: usuario.value.es_super_admin ?? false,
    password: '', password_confirmation: '', invitar: true,
    tienda_default_id: usuario.value.tienda_default_id,
  }
  actionError.value = ''
  showEditModal.value = true
}

async function submitEdit() {
  actionError.value = ''
  if (!editForm.value.nombre.trim()) {
    actionError.value = 'El nombre es obligatorio.'
    return
  }
  // Quien no usa el programa no tiene correo: no se le exige para guardar la ficha.
  const correo = (editForm.value.email ?? '').trim()
  if (!correo && !editForm.value.no_usa_programa) {
    actionError.value = 'El email es obligatorio.'
    return
  }
  editLoading.value = true
  const { acceso_reglas_comision: reglas, ...modulos } = modulosParaGuardar(editForm.value, { arquetipo: editArquetipo.value, editando: true })
  // "Cambia las reglas" solo viaja si se movió: lo da o lo quita únicamente
  // quien ya lo tiene (el servidor lo revisa), y así no frena la ficha.
  if (reglas !== !!usuario.value.acceso_reglas_comision) modulos.acceso_reglas_comision = reglas
  try {
    const { data } = await updateUsuario(usuario.value.id, {
      nombre: editForm.value.nombre.trim(),
      cedula: editForm.value.cedula.trim() || null,
      telefono: editForm.value.telefono.trim() || null,
      email: correo || null,
      rol_id: editForm.value.rol_id,
      independiente: editEsIndependiente.value,
      apto_comisiones: editForm.value.apto_comisiones,
      apto_compartir_ventas: !esDeVentas.value && editForm.value.apto_compartir_ventas,
      apto_produccion: editForm.value.apto_produccion,
      no_usa_programa: editForm.value.no_usa_programa,
      // Solo viaja si se escribió: en blanco significa "déjala como está".
      ...(editForm.value.password && !seInvita.value
        ? { password: editForm.value.password, password_confirmation: editForm.value.password_confirmation }
        : {}),
      ...(seInvita.value ? { invitar: true } : {}),
      // La marca de super admin solo la manda quien es super admin.
      ...(authStore.usuario?.es_super_admin ? { es_super_admin: editForm.value.es_super_admin } : {}),
      // Responder por herramientas vale también para quien no usa el programa.
      lleva_encargos: editForm.value.lleva_encargos,
      ...modulos,
      tienda_default_id: editMostrarTienda.value ? (editForm.value.tienda_default_id || null) : null,
    })
    // Si cambió de tienda y estaba en un equipo de comisiones, el servidor
    // ya lo trasladó: se le dice para que no vaya a hacerlo a mano.
    if (data?.traslado_comisiones) {
      const t = data.traslado_comisiones
      toast.info(!t.hasta
        ? 'Salió de ventas: desde el próximo mes ya no está en el equipo de bonificaciones de su tienda.'
        : t.traslado
          ? 'Cambió de tienda: quedó trasladado en Bonificaciones (este mes por días, y desde el próximo en el equipo de la nueva tienda).'
          : 'Cambió de tienda: desde el próximo mes queda en el equipo de la nueva tienda en Bonificaciones. Este mes ya tenía un traslado registrado y no se tocó.')
    }
    if (data?.invitacion_fallo) toast.error(data.invitacion_fallo)
    else if (seInvita.value) toast.success(`Invitación enviada a ${correo}.`)
    showEditModal.value = false
    await cargarUsuario()
  } catch (e) {
    const data = e.response?.data
    if (data?.errors) {
      actionError.value = Object.values(data.errors).flat().join(' ')
    } else {
      actionError.value = data?.message ?? 'Error al actualizar el usuario.'
    }
  } finally {
    editLoading.value = false
  }
}

function formatFecha(dateStr) {
  if (!dateStr) return ''
  const d = new Date(dateStr)
  return d.toLocaleDateString('es-CO', { day: '2-digit', month: 'short', year: 'numeric' })
}

onMounted(async () => {
  cargarUsuario()
  getTiendas().then(({ data }) => { tiendas.value = data }).catch(() => {})
  try {
    const { data } = await getRoles()
    roles.value = data
  } catch {}
})
</script>

<template>
  <div class="p-4 pantalla space-y-4 pb-8">
    <!-- Header -->
    <div class="flex items-center gap-3">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800 flex-1 truncate">
        {{ usuario?.nombre ?? 'Cargando...' }}
      </h2>
      <span
        v-if="usuario"
        :class="[
          'inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium',
          usuario.arquetipo === 'supervisor'  ? 'bg-blue-100 text-blue-700' :
          usuario.arquetipo === 'conductor'   ? 'bg-amber-100 text-amber-700' :
          usuario.arquetipo === 'taller'      ? 'bg-orange-100 text-orange-700' :
          usuario.arquetipo === 'despachador' ? 'bg-purple-100 text-purple-700' :
          'bg-gray-100 text-gray-600'
        ]"
      >
        {{ rolLabel }}
      </span>
    </div>

    <!-- Loading -->
    <AppSpinner v-if="loading" />

    <!-- Error -->
    <div v-else-if="error" class="bg-red-50 rounded-xl px-4 py-3 text-sm text-red-600">
      {{ error }}
    </div>

    <template v-else-if="usuario">
      <div class="dos-columnas">
      <div class="columna">
      <!-- Info del usuario -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3 text-sm">
        <p class="text-xs font-semibold text-gray-500 uppercase mb-2">Información</p>
        <InvitarCorreo v-if="!usuario.no_usa_programa" :usuario="usuario" />
        <div class="flex items-center gap-3">
          <IdentificationIcon class="w-5 h-5 text-gray-400 flex-shrink-0" />
          <div>
            <p class="text-xs text-gray-400">Documento</p>
            <p class="font-medium text-gray-800">{{ usuario.cedula || 'Sin anotar' }}</p>
          </div>
        </div>
        <div class="flex items-center gap-3">
          <PhoneIcon class="w-5 h-5 text-gray-400 flex-shrink-0" />
          <div class="min-w-0">
            <p class="text-xs text-gray-400">Teléfono</p>
            <a v-if="usuario.telefono" :href="`tel:${usuario.telefono.replace(/[^\d+]/g, '')}`" class="font-medium text-blue-600">{{ usuario.telefono }}</a>
            <p v-else class="font-medium text-gray-800">Sin anotar</p>
          </div>
        </div>
        <div v-if="usuario.emergencia_nombre || usuario.emergencia_telefono" class="flex items-center gap-3">
          <PhoneIcon class="w-5 h-5 text-red-500 flex-shrink-0" />
          <div class="min-w-0">
            <p class="text-xs text-gray-400">En una emergencia</p>
            <p class="font-medium text-gray-800 break-words">{{ usuario.emergencia_nombre || 'Sin nombre' }}</p>
            <a v-if="usuario.emergencia_telefono" :href="`tel:${usuario.emergencia_telefono.replace(/[^\d+]/g, '')}`" class="font-medium text-blue-600">{{ usuario.emergencia_telefono }}</a>
          </div>
        </div>
        <div v-if="usuario.independiente" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🧭</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Vinculación</p>
            <p class="font-medium text-amber-700">Vendedor independiente</p>
            <p class="text-xs text-gray-500">No pertenece a ninguna tienda · lleva su propia caja</p>
          </div>
        </div>
        <div v-if="usuario.facturacion" class="flex items-center gap-3">
          <BanknotesIcon class="w-5 h-5 text-green-500 flex-shrink-0" />
          <div>
            <p class="text-xs text-gray-400">Función especial</p>
            <p class="font-medium text-green-700">Facturación electrónica habilitada</p>
          </div>
        </div>
        <div v-if="usuario.acceso_redes" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">📱</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Módulo de redes</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.recarga_telas" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🧵</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Módulo de telas</p>
            <p class="font-medium text-pink-700">Puede recargar telas</p>
          </div>
        </div>
        <div v-if="usuario.acceso_surtir" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">📦</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Módulo de Surtir</p>
            <p class="font-medium text-purple-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.acceso_costos" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🧮</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Módulo de Costos</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.acceso_entregas" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🚚</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Entrega directa</p>
            <p class="font-medium text-green-700">Puede entregar sus órdenes</p>
          </div>
        </div>
        <div v-if="usuario.acceso_proveedores" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🏭</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Proveedores</p>
            <p class="font-medium text-blue-700">Puede crear y editar</p>
          </div>
        </div>
        <div v-if="usuario.acceso_reserva" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🏗️</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Reserva / Fábrica</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <!-- Encargos: se entra a la ficha desde acá. Ir a buscar a la misma
             persona otra vez dentro del módulo, sabiendo ya en cuál se está,
             es el paso que hace que nadie mire lo que alguien tiene a cargo. -->
        <div v-if="usuario.lleva_encargos" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🧰</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Encargos</p>
            <button
              @click="router.push({ name: 'encargo-trabajador', params: { id: usuario.id } })"
              class="font-medium text-teal-700 hover:text-teal-800"
            >
              Ver de qué responde →
            </button>
          </div>
        </div>
        <div v-if="usuario.acceso_encargos" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🧰</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Módulo de Encargos</p>
            <p class="font-medium text-teal-700">
              {{ usuario.revisa_encargos ? 'Hace las revisiones — le llega el aviso del día' : 'Puede ver quién tiene qué' }}
            </p>
          </div>
        </div>
        <div v-if="usuario.acceso_compras" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🛒</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Módulo de Compras</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.puede_fv2_sin_iva" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🧾</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">FV2</p>
            <p class="font-medium text-blue-700">Puede crear FV2 sin restar el IVA</p>
          </div>
        </div>
        <div v-if="usuario.ve_todas_ordenes && usuario.arquetipo === 'vendedor'" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">👁️</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Visibilidad de órdenes</p>
            <p class="font-medium text-blue-700">Ve todas las órdenes</p>
          </div>
        </div>
        <div v-if="usuario.acceso_despacho" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🚚</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Despacho (logística de entregas)</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.acceso_produccion" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">🛠️</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Producción</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.acceso_finanzas" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">📈</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Finanzas</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.acceso_reportes && usuario.arquetipo !== 'supervisor'" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">📊</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Reportes</p>
            <p class="font-medium text-blue-700">Ve los de toda la empresa</p>
          </div>
        </div>
        <div v-if="usuario.acceso_nomina" class="flex items-center gap-3">
          <div class="w-5 h-5 flex-shrink-0 flex items-center justify-center">
            <span class="text-sm">💵</span>
          </div>
          <div>
            <p class="text-xs text-gray-400">Nómina</p>
            <p class="font-medium text-blue-700">Acceso habilitado</p>
          </div>
        </div>
        <div v-if="usuario.tienda_default && !usuario.independiente && !arquetiposSinTienda.includes(usuario.arquetipo)" class="flex items-center gap-3">
          <MapPinIcon class="w-5 h-5 text-gray-400 flex-shrink-0" />
          <div>
            <p class="text-xs text-gray-400">Tienda predeterminada</p>
            <p class="font-medium text-gray-800">{{ usuario.tienda_default.nombre }}</p>
          </div>
        </div>
        <div v-if="usuario.dos_pasos || usuario.dos_pasos_obligatorio" class="flex items-center gap-3">
          <DevicePhoneMobileIcon class="w-5 h-5 text-gray-400 flex-shrink-0" />
          <div>
            <p class="text-xs text-gray-400">Código para entrar</p>
            <p class="font-medium" :class="usuario.dos_pasos ? 'text-gray-800' : 'text-amber-700'">{{ usuario.dos_pasos ? 'Activado' : 'Le toca y no lo ha activado' }}</p>
          </div>
        </div>
        <div class="flex items-center gap-3">
          <CalendarIcon class="w-5 h-5 text-gray-400 flex-shrink-0" />
          <div>
            <p class="text-xs text-gray-400">Fecha de registro</p>
            <p class="font-medium text-gray-800">{{ formatFecha(usuario.created_at) }}</p>
          </div>
        </div>
        <div class="flex items-center gap-3">
          <component
            :is="usuario.activo ? CheckCircleIcon : XCircleIcon"
            class="w-5 h-5 flex-shrink-0"
            :class="usuario.activo ? 'text-green-500' : 'text-red-500'"
          />
          <div>
            <p class="text-xs text-gray-400">Estado</p>
            <p class="font-medium" :class="usuario.activo ? 'text-green-600' : 'text-red-600'">
              {{ usuario.activo ? 'Activo' : 'Inactivo' }}
            </p>
          </div>
        </div>
      </div>
      </div>

      <div class="columna">
      <!-- Acciones -->
      <div class="space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Acciones</p>

        <!-- Editar -->
        <button
          @click="openEditModal"
          class="w-full bg-blue-600 text-white rounded-xl py-3 text-sm font-semibold hover:bg-blue-700 transition-colors flex items-center justify-center gap-2"
        >
          <PencilIcon class="w-5 h-5" />
          Editar usuario
        </button>

        <!-- Reset password -->
        <button
          @click="openResetModal"
          class="w-full bg-amber-50 text-amber-700 rounded-xl py-3 text-sm font-semibold hover:bg-amber-100 transition-colors flex items-center justify-center gap-2"
        >
          <KeyIcon class="w-5 h-5" />
          Resetear contraseña
        </button>

        <!-- Perdió el celular de los códigos -->
        <button
          v-if="usuario.dos_pasos && usuario.id !== authStore.usuario?.id" type="button"
          @click="quitarCodigo"
          class="w-full bg-amber-50 text-amber-700 rounded-xl py-3 text-sm font-semibold hover:bg-amber-100 transition-colors flex items-center justify-center gap-2"
        >
          <DevicePhoneMobileIcon class="w-5 h-5" />
          Quitarle el código para entrar
        </button>

        <!-- Desactivar: de último, que no se toque por error -->
        <button
          @click="toggleEstado"
          :disabled="actionLoading"
          :class="[
            'w-full rounded-xl py-3 text-sm font-semibold transition-colors flex items-center justify-center gap-2',
            usuario.activo
              ? 'bg-red-50 text-red-600 hover:bg-red-100'
              : 'bg-green-50 text-green-600 hover:bg-green-100'
          ]"
        >
          <component :is="usuario.activo ? XCircleIcon : CheckCircleIcon" class="w-5 h-5" />
          {{ actionLoading ? 'Procesando...' : (usuario.activo ? 'Desactivar usuario' : 'Activar usuario') }}
        </button>

        <!-- Action error -->
        <p v-if="actionError" class="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ actionError }}</p>
      </div>

      <!-- Si es vendedor: estadísticas embebidas -->
      <div v-if="usuario.arquetipo === 'vendedor' && usuario.stats" class="space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Estadísticas del vendedor</p>

        <!-- KPIs -->
        <div class="grid grid-cols-2 gap-3">
          <div class="bg-white rounded-xl shadow-sm p-3 text-center">
            <p class="text-xl font-bold text-gray-800">{{ usuario.stats.total_ordenes }}</p>
            <p class="text-xs text-gray-400 mt-0.5">Órdenes</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-3 text-center">
            <p
              class="text-xl font-bold"
              :class="usuario.stats.saldo_pendiente > 0 ? 'text-red-600' : 'text-green-600'"
            >
              ${{ usuario.stats.saldo_pendiente?.toLocaleString('es-CO') ?? '0' }}
            </p>
            <p class="text-xs text-gray-400 mt-0.5">Saldo pend.</p>
          </div>
        </div>

        <p v-if="!usuario.stats.total_ordenes" class="text-sm text-gray-400 text-center py-4">
          Este vendedor aún no tiene órdenes.
        </p>
      </div>

      <!-- Va a cubrir o a apoyar en otra tienda unos días (no supervisores ni
           independientes: el servidor tampoco los deja). -->
      <ReemplazosTrabajador
        v-if="usuario.activo && !usuario.independiente && usuario.arquetipo !== 'supervisor' && usuario.tienda_default_id"
        :usuario="usuario"
      />

      <!-- Qué avisos le llegan (un trabajador sin programa no recibe ninguno) -->
      <NotificacionesTrabajador v-if="!usuario.no_usa_programa" :usuario-id="usuario.id" />
      </div>
      </div>
    </template>

    <!-- Modal: Resetear contraseña -->
    <Transition name="fade">
      <div v-if="showResetModal" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="showResetModal = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-5 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-lg font-bold text-gray-800">Resetear contraseña</h3>
            <button @click="showResetModal = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <p class="text-sm text-gray-500">Para: <strong>{{ usuario?.nombre }}</strong></p>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Nueva contraseña</label>
            <input
              v-model="nuevaPassword"
              type="password"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              placeholder="Mínimo 8 caracteres"
            />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Confirmar contraseña</label>
            <input
              v-model="confirmacionPassword"
              type="password"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              placeholder="Repetir contraseña"
            />
          </div>
          <p v-if="actionError" class="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ actionError }}</p>
          <div class="flex gap-3">
            <button @click="showResetModal = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="doResetPassword" :disabled="actionLoading" class="flex-1 bg-amber-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-amber-700 disabled:opacity-50">
              {{ actionLoading ? 'Guardando...' : 'Guardar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Editar usuario -->
    <Transition name="fade">
      <div v-if="showEditModal" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="showEditModal = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md flex flex-col max-h-[90vh]">

          <!-- Cabecera fija -->
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <h3 class="text-lg font-bold text-gray-800">Editar usuario</h3>
            <button @click="showEditModal = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>

          <!-- Cuerpo scrollable -->
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">
            <!-- Rangos: si quien mira no puede cambiarle permisos, se dice aquí
                 (el servidor lo frena igual). -->
            <p v-if="usuario.no_lo_puedes_cambiar" class="text-xs font-medium text-amber-700 border border-amber-300 rounded-xl px-3 py-2">
              {{ usuario.no_lo_puedes_cambiar }}
              {{ usuario.id === authStore.usuario?.id ? 'Tus demás datos sí.' : 'Puedes cambiar sus datos, no sus permisos, su correo ni su contraseña.' }}
            </p>
            <label v-if="authStore.usuario?.es_super_admin" class="flex items-start gap-3 py-2 px-3 border border-gray-200 rounded-xl cursor-pointer">
              <input type="checkbox" v-model="editForm.es_super_admin" class="mt-0.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
              <span>
                <span class="text-sm font-semibold text-gray-800">Super admin</span>
                <span class="block text-xs text-gray-500">Le cambia los permisos a todos, también a los supervisores, y maneja los roles. Sigue siendo lo que es su rol.</span>
              </span>
            </label>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Nombre</label>
              <input v-model="editForm.nombre" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label for="edit-cedula" class="block text-sm font-medium text-gray-700 mb-1">Documento</label>
                <input id="edit-cedula" v-model="editForm.cedula" v-numero="'documento'" maxlength="20" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div>
                <label for="edit-telefono" class="block text-sm font-medium text-gray-700 mb-1">Teléfono</label>
                <input id="edit-telefono" v-model="editForm.telefono" v-numero="'tel'" maxlength="30" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>
            <div class="flex items-start gap-3 bg-amber-50 border border-amber-200 rounded-lg p-3">
              <input
                id="edit-no-usa-programa"
                type="checkbox"
                v-model="editForm.no_usa_programa"
                class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
              />
              <div>
                <label for="edit-no-usa-programa" class="text-sm font-medium text-gray-700 cursor-pointer">Este trabajador no usa el programa</label>
                <p class="text-xs text-gray-500 mt-0.5">
                  Para la gente de fábrica: no lleva correo ni contraseña y solo aparece en
                  Nómina y al anotar quién hizo un paso. Al desmarcarlo hay que darle correo
                  y contraseña; su historial —nómina, pasos, calificaciones— se conserva.
                </p>
              </div>
            </div>

            <div v-if="!editForm.no_usa_programa">
              <label class="block text-sm font-medium text-gray-700 mb-1">
                Email <span v-if="!usuario.email" class="text-red-500">*</span>
              </label>
              <input v-model="editForm.email" type="email" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>

            <label v-if="estrenaCuenta" class="flex items-start gap-2 text-sm text-gray-700">
              <input v-model="editForm.invitar" type="checkbox" class="mt-0.5 w-4 h-4" />
              <span>Invitarlo por correo <span class="block text-xs text-gray-500">Entra con su Google o pone su propia contraseña.</span></span>
            </label>
            <div v-if="!editForm.no_usa_programa && !seInvita" class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">
                  Contraseña <span v-if="!usuario.email" class="text-red-500">*</span>
                </label>
                <input v-model="editForm.password" type="password" autocomplete="new-password"
                  :placeholder="usuario.email ? 'Dejar en blanco para no cambiarla' : 'Mínimo 8 caracteres'"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Repetir</label>
                <input v-model="editForm.password_confirmation" type="password" autocomplete="new-password"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Rol</label>
              <select v-model="editForm.rol_id" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.nombre }}</option>
              </select>
            </div>
            <div v-if="editPuedeSerIndependiente" class="flex items-start gap-3 py-2 px-3 bg-amber-50 border border-amber-200 rounded-xl">
              <input
                id="edit-independiente"
                type="checkbox"
                v-model="editForm.independiente"
                class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
              />
              <div>
                <label for="edit-independiente" class="text-sm font-medium text-gray-800 cursor-pointer">Vendedor independiente</label>
                <p class="text-xs text-gray-600 mt-0.5">
                  No pertenece a ninguna tienda. Su plata va a su propia caja, no a la de una tienda,
                  y aparece con su nombre en las estadísticas.
                </p>
              </div>
            </div>
            <div v-if="editMostrarTienda">
              <label class="block text-sm font-medium text-gray-700 mb-1">Tienda{{ editRequiereTienda ? '' : ' (opcional)' }}</label>
              <select v-model="editForm.tienda_default_id" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                <option value="">{{ editArquetipo === 'supervisor' ? 'Sin tienda (jefe)' : 'Seleccionar...' }}</option>
                <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
              </select>
              <p v-if="editArquetipo === 'supervisor'" class="text-xs text-gray-500 mt-1">
                "Sin tienda" es para un jefe que no pertenece a ninguna en particular — no le toca el reparto de bonificaciones de ninguna tienda.
              </p>
              <!-- Cambiar la tienda es un traslado: si se cubre a alguien
                   unos días, eso va en "Reemplazos y apoyos" de esta ficha. -->
              <p v-else-if="usuario && Number(editForm.tienda_default_id) !== Number(usuario.tienda_default_id)" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mt-1">
                Cambiar la tienda es un <strong>traslado definitivo</strong>: si está en el equipo de bonificaciones, desde hoy cuenta en la nueva y desde el próximo mes pasa a su equipo.
                Si solo va a cubrir o a apoyar unos días, no cambies la tienda: usa "Va a otra tienda" en Reemplazos y apoyos.
              </p>
            </div>
            <p v-else-if="editEsIndependiente" class="text-xs text-gray-500 bg-gray-50 rounded-lg px-3 py-2">
              No se elige tienda: al ser independiente no pertenece a ninguna.
            </p>
            <div v-if="!usuario.no_usa_programa" class="flex items-start gap-3 py-1">
              <input
                id="edit-apto-comisiones"
                type="checkbox"
                v-model="editForm.apto_comisiones"
                @change="alPrenderAptoVentas"
                class="mt-0.5 rounded border-gray-300 text-green-600 focus:ring-green-500"
              />
              <div>
                <label for="edit-apto-comisiones" class="text-sm font-medium text-gray-700 cursor-pointer">Apto para ventas</label>
                <p class="text-xs text-gray-500 mt-0.5">
                  Hace ventas, así que le corresponde bonificación.
                  <template v-if="!esDeVentas">
                    Puede quedar como el vendedor de una orden. Al prenderlo se le abren Nueva orden y Órdenes.
                  </template>
                </p>
              </div>
            </div>
            <!-- Quien no es de ventas pero ayuda a cerrar alguna (un conductor):
                 sale en la lista de co-vendedor. Vendedores y supervisores ya salen. -->
            <div v-if="!esDeVentas" class="flex items-start gap-3 py-1">
              <input
                id="edit-apto-compartir"
                type="checkbox"
                v-model="editForm.apto_compartir_ventas"
                class="mt-0.5 rounded border-gray-300 text-green-600 focus:ring-green-500"
              />
              <div>
                <label for="edit-apto-compartir" class="text-sm font-medium text-gray-700 cursor-pointer">Apto para compartir ventas</label>
                <p class="text-xs text-gray-500 mt-0.5">
                  Sale de co-vendedor en Nueva orden y Editar orden. No es de una tienda: cobra su bonificación
                  sobre su mitad y esa mitad no suma a ninguna meta.
                </p>
              </div>
            </div>
            <div class="flex items-start gap-3 py-1">
              <input
                id="edit-apto-produccion"
                type="checkbox"
                :checked="usuario.no_usa_programa || editForm.apto_produccion"
                :disabled="usuario.no_usa_programa"
                @change="editForm.apto_produccion = $event.target.checked"
                class="mt-0.5 rounded border-gray-300 text-orange-600 focus:ring-orange-500 disabled:opacity-60"
              />
              <div>
                <label for="edit-apto-produccion" class="text-sm font-medium text-gray-700 cursor-pointer">Apto para producción</label>
                <p class="text-xs text-gray-500 mt-0.5">
                  <template v-if="usuario.no_usa_programa">
                    Quien no usa el programa es del taller: va marcado siempre.
                  </template>
                  <template v-else>
                    Sale en las listas de producción: para ponerlo de encargado de un proceso
                    y para anotarlo como que hizo un paso.
                  </template>
                </p>
              </div>
            </div>
            <!-- Encargos. Fuera de cualquier condición de rol: el de los dos
                 taladros suele ser justo el que no entra al programa. -->
            <div class="flex items-start gap-3 py-2 px-3 bg-teal-50 border border-teal-200 rounded-xl">
              <input
                id="edit-lleva-encargos"
                type="checkbox"
                v-model="editForm.lleva_encargos"
                class="mt-0.5 rounded border-gray-300 text-teal-600 focus:ring-teal-500"
              />
              <div>
                <label for="edit-lleva-encargos" class="text-sm font-medium text-gray-800 cursor-pointer">Responde por herramientas o equipos</label>
                <p class="text-xs text-gray-600 mt-0.5">
                  Prende el módulo de <strong>Encargos</strong> para esta persona: qué se le entregó
                  y la revista cada cierto tiempo para marcar qué está bien, qué se dañó y qué se perdió.
                </p>
              </div>
            </div>
            <ListaDeModulos
              v-if="!editForm.no_usa_programa" editando
              :form="editForm" :rol="editRol" :sin-tienda="!editEsIndependiente && (!editMostrarTienda || !editForm.tienda_default_id)"
            />
            <p v-if="actionError" class="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ actionError }}</p>
          </div>

          <!-- Pie fijo -->
          <div class="px-5 pb-5 pt-3 border-t border-gray-100 flex-shrink-0 flex gap-3">
            <button @click="showEditModal = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="submitEdit" :disabled="editLoading" class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
              {{ editLoading ? 'Guardando...' : 'Guardar' }}
            </button>
          </div>

        </div>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
