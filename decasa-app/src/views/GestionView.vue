<script setup>
import IconoS from '@/components/common/IconoS.vue'
import { ref, computed, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useToast } from '@/composables/useToast'
import { getTiendasAdmin, crearTienda, actualizarTienda, eliminarTienda } from '@/api/tiendas'
import CerrarTiendaModal from '@/components/gestion/CerrarTiendaModal.vue'
import { getRoles, crearRol, actualizarRol, eliminarRol } from '@/api/roles'
import { useAuthStore } from '@/stores/auth'
import ListaDeModulos from '@/components/usuarios/ListaDeModulos.vue'
import { NOMBRE_DE_CAMPO, modulosDeArranque, modulosDelRol, modulosParaGuardar } from '@/utils/modulosDeVenta'
import {
  Cog6ToothIcon,
  BuildingStorefrontIcon,
  PlusIcon,
  PencilSquareIcon,
  TrashIcon,
  XMarkIcon,
  MapPinIcon,
  PhoneIcon,
  WrenchScrewdriverIcon,
  UserGroupIcon,
} from '@heroicons/vue/24/outline'
import ModulosPanel from '@/components/gestion/ModulosPanel.vue'
import HerramientasPanel from '@/components/gestion/HerramientasPanel.vue'
import CatalogosPanel from '@/components/gestion/CatalogosPanel.vue'
import DocumentosPanel from '@/components/gestion/DocumentosPanel.vue'
import AjustesPanel from '@/components/gestion/AjustesPanel.vue'
import AuditoriaPanel from '@/components/gestion/AuditoriaPanel.vue'
import EditorHorario from '@/components/gestion/EditorHorario.vue'
import { copiaHorario, horarioParaGuardar, horarioValido } from '@/utils/horario'
import { confirmar } from '@/composables/useConfirmar'

const router = useRouter()
const toast  = useToast()

const tab = ref('roles')

// Roles y Tiendas son quién trabaja y dónde; Módulos y Herramientas son cómo
// se llama y qué dice el programa en esta empresa; Documentos, qué dicen los
// papeles que se firman o se entregan; Ajustes, interruptores de cómo trabaja
// el sistema (p. ej. si se califica al taller).
const TABS = [
  { valor: 'roles',        label: 'Roles' },
  { valor: 'tiendas',      label: 'Tiendas' },
  { valor: 'modulos',      label: 'Módulos' },
  { valor: 'herramientas', label: 'Herram.' },
  { valor: 'catalogos',    label: 'Catálogos' },
  { valor: 'documentos',   label: 'Docs.' },
  { valor: 'ajustes',      label: 'Ajustes' },
  // Bitácora de auditoría (2026-12-21): quién cambió qué. La regla de quién
  // la ve la pone el servidor (super admin, o supervisores si no hay ninguno).
  { valor: 'auditoria',    label: 'Auditoría' },
]

// ── Roles (puestos de trabajo) ────────────────────────────────────────────
const ARQUETIPOS = [
  { valor: 'vendedor',    etiqueta: 'Vende y genera bonificación' },
  { valor: 'supervisor',  etiqueta: 'Administra el negocio' },
  { valor: 'conductor',   etiqueta: 'Conduce y entrega' },
  { valor: 'taller',      etiqueta: 'Fabrica y lleva caja propia' },
  { valor: 'despachador', etiqueta: 'Recibe y despacha producción' },
]

const roles         = ref([])
const cargandoRoles = ref(true)
const mostrarFormRol = ref(false)
const editandoRol    = ref(null)
// `modulos`: campo => prendido, la misma forma de la ficha del trabajador.
const formRol         = ref({ nombre: '', arquetipo: 'vendedor', modulos: modulosDeArranque({ arquetipo: 'vendedor' }) })
// Rangos: con super admin, los roles los crea y los cambia solo él (el
// servidor lo vuelve a mirar). Sin super admin, como antes.
const auth = useAuthStore()
const puedeTocarRoles = computed(() => !auth.usuario?.hay_super_admin || !!auth.usuario?.es_super_admin)
const nombreModulo = (c) => NOMBRE_DE_CAMPO[c] ?? c
const modulosDelFormRol = () => Object.entries(modulosParaGuardar(formRol.value.modulos, { arquetipo: formRol.value.arquetipo, paraRol: true }))
  .filter(([c, v]) => v && c !== 'acceso_reglas_comision').map(([c]) => c)
// En un rol nuevo, los módulos arrancan con los de su tipo.
function alCambiarTipoDeRol() {
  if (!editandoRol.value) formRol.value.modulos = modulosDeArranque({ arquetipo: formRol.value.arquetipo })
}
const guardandoRol    = ref(false)

async function cargarRoles() {
  cargandoRoles.value = true
  try {
    const { data } = await getRoles(true)
    roles.value = data
  } catch {
    toast.error('No se pudo cargar la lista de roles')
  } finally {
    cargandoRoles.value = false
  }
}
onMounted(cargarRoles)

function etiquetaArquetipo(valor) {
  return ARQUETIPOS.find(a => a.valor === valor)?.etiqueta ?? valor
}

function abrirNuevoRol() {
  editandoRol.value = null
  formRol.value = { nombre: '', arquetipo: 'vendedor', modulos: modulosDeArranque({ arquetipo: 'vendedor' }) }
  mostrarFormRol.value = true
}

function abrirEditarRol(r) {
  editandoRol.value = r.id
  formRol.value = { nombre: r.nombre, arquetipo: r.arquetipo, modulos: modulosDeArranque(r) }
  mostrarFormRol.value = true
}

async function guardarRol() {
  if (!formRol.value.nombre.trim()) {
    toast.error('El nombre es obligatorio')
    return
  }
  const modulos = modulosDelFormRol()
  // Cambiar lo que trae un rol les cambia a todos los que lo tienen.
  const rol = roles.value.find(r => r.id === editandoRol.value)
  const de = rol ? modulosDelRol(rol) : []
  const da = modulos.filter(c => !de.includes(c)).map(nombreModulo)
  const quita = de.filter(c => !modulos.includes(c)).map(nombreModulo)
  if (rol?.usuarios_count > 0 && (da.length || quita.length)) {
    const n = rol.usuarios_count
    const detalle = [da.length && `Se prende: ${da.join(', ')}.`, quita.length && `Se apaga: ${quita.join(', ')}.`].filter(Boolean).join(' ')
    if (!await confirmar(`¿Cambiar el rol "${rol.nombre}"? Lo ${n === 1 ? 'tiene 1 trabajador' : `tienen ${n} trabajadores`} y les cambia de una. ${detalle} Lo que le ajustaste a cada uno en su ficha no se toca.`, { boton: 'Cambiar', tono: 'aviso' })) return
  }
  guardandoRol.value = true
  try {
    if (editandoRol.value) {
      // El arquetipo no se puede cambiar después de creado.
      await actualizarRol(editandoRol.value, { nombre: formRol.value.nombre.trim(), modulos_venta: modulos })
      toast.success('Rol actualizado')
    } else {
      await crearRol({ nombre: formRol.value.nombre.trim(), arquetipo: formRol.value.arquetipo, modulos_venta: modulos })
      toast.success('Rol creado')
    }
    mostrarFormRol.value = false
    await cargarRoles()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardandoRol.value = false
  }
}

async function eliminarRolItem(r) {
  if (!await confirmar(`¿Eliminar el rol "${r.nombre}"? Si algún trabajador lo tiene asignado, se desactiva en vez de borrarse.`, { boton: 'Eliminar', tono: 'peligro' })) return
  try {
    const { data } = await eliminarRol(r.id)
    toast.success(data?.message ?? 'Rol eliminado')
    await cargarRoles()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo eliminar')
  }
}

async function reactivarRol(r) {
  try {
    await actualizarRol(r.id, { activo: true })
    toast.success('Rol reactivado')
    await cargarRoles()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo reactivar')
  }
}

const rolesActivos   = computed(() => roles.value.filter(r => r.activo))
const rolesInactivos = computed(() => roles.value.filter(r => !r.activo))

// ── Tiendas ──────────────────────────────────────────────────────────────
const tiendas   = ref([])
const cargando  = ref(true)

// Lo público (visible_publico, nombre_publico, maps_url, horario) es lo que
// copian los asesores en Herramientas y lo que dice Elena (usuario,
// 2026-12-09). Una tienda nueva arranca visible: casi siempre es una sede.
const vacio = () => ({
  nombre: '', ciudad: '', direccion: '', telefono: '', es_fabrica: false, es_independientes: false,
  visible_publico: true, nombre_publico: '', maps_url: '', horario: null, grupo_secuencia: '',
})
const mostrarForm = ref(false)
const editando     = ref(null)
const form          = ref(vacio())
const guardando     = ref(false)

async function cargarTiendas() {
  cargando.value = true
  try {
    const { data } = await getTiendasAdmin()
    tiendas.value = data
  } catch {
    toast.error('No se pudo cargar la lista de tiendas')
  } finally {
    cargando.value = false
  }
}
onMounted(cargarTiendas)

function abrirNueva() {
  editando.value = null
  form.value = vacio()
  zonaAntes.value = ''
  escribiendoZona.value = false
  mostrarForm.value = true
}

function abrirEditar(t) {
  editando.value = t.id
  form.value = {
    nombre: t.nombre, ciudad: t.ciudad ?? '', direccion: t.direccion ?? '', telefono: t.telefono ?? '',
    es_fabrica: !!t.es_fabrica, es_independientes: !!t.es_independientes,
    visible_publico: !!t.visible_publico, nombre_publico: t.nombre_publico ?? '', maps_url: t.maps_url ?? '',
    horario: t.horario ? copiaHorario(t.horario) : null,
    grupo_secuencia: t.grupo_secuencia ?? '',
  }
  zonaAntes.value = t.grupo_secuencia ?? ''
  escribiendoZona.value = false
  mostrarForm.value = true
}

function cerrarForm() {
  mostrarForm.value = false
}

async function guardar() {
  if (!form.value.nombre.trim()) {
    toast.error('El nombre es obligatorio')
    return
  }
  if (form.value.horario && !horarioValido(form.value.horario)) {
    toast.error('Revisa el horario propio de la sede.')
    return
  }
  guardando.value = true
  try {
    const payload = {
      nombre: form.value.nombre.trim(),
      ciudad: form.value.ciudad.trim() || null,
      direccion: form.value.direccion.trim() || null,
      telefono: form.value.telefono.trim() || null,
      es_fabrica: form.value.es_fabrica,
      es_independientes: form.value.es_independientes,
      visible_publico: form.value.visible_publico,
      nombre_publico: form.value.nombre_publico.trim() || null,
      maps_url: form.value.maps_url.trim() || null,
      horario: form.value.horario ? horarioParaGuardar(form.value.horario) : null,
      grupo_secuencia: String(form.value.grupo_secuencia ?? '').trim() || null,
    }
    if (editando.value) {
      await actualizarTienda(editando.value, payload)
      toast.success('Tienda actualizada')
    } else {
      await crearTienda(payload)
      toast.success('Tienda creada')
    }
    mostrarForm.value = false
    await cargarTiendas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardando.value = false
  }
}

// Asistente de cierre (CerrarTiendaModal).
const cerrandoTienda = ref(null)

async function eliminar(t) {
  if (!await confirmar(`¿Eliminar "${t.nombre}"? Si tiene datos asociados, se desactiva en vez de borrarse.`, { boton: 'Eliminar', tono: 'peligro' })) return
  try {
    const { data } = await eliminarTienda(t.id)
    toast.success(data?.message ?? 'Tienda eliminada')
    await cargarTiendas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo eliminar')
  }
}

async function reactivar(t) {
  try {
    await actualizarTienda(t.id, { activa: true })
    toast.success('Tienda reactivada')
    await cargarTiendas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo reactivar')
  }
}

const activas   = computed(() => tiendas.value.filter(t => t.activa))

// Consecutivo de las órdenes (Fase 5, 2026-12-23). Antes se decidía por el
// nombre de la tienda escrito en el código; ahora es un dato de cada tienda.
// Las que comparten consecutivo cuentan juntas (en Decasa: Armenia y Pereira).
const zonaAntes = ref('')
const zonasExistentes = computed(() =>
  [...new Set(tiendas.value.map(t => t.grupo_secuencia).filter(Boolean))].sort())
const zonaEscrita = computed(() => String(form.value.grupo_secuencia ?? '').trim())
const zonaNueva = computed(() => zonaEscrita.value && !zonasExistentes.value.includes(zonaEscrita.value))
const escribiendoZona = ref(false)
const zonaCambio = computed(() => !!editando.value && zonaEscrita.value !== (zonaAntes.value || ''))
function tiendasDeZona(z) {
  return tiendas.value.filter(t => t.grupo_secuencia === z && t.id !== editando.value).map(t => t.nombre)
}
function etiquetaZona(z) {
  return z ? z.replace(/_/g, ' ').replace(/^./, c => c.toUpperCase()) : ''
}
const inactivas = computed(() => tiendas.value.filter(t => !t.activa))


</script>

<template>
  <div class="pantalla px-4 py-4 pb-24">
    <div class="flex items-center gap-3 mb-4">
      <button @click="router.back()" class="text-blue-600 text-sm font-medium">← Atrás</button>
      <h1 class="text-lg font-bold text-gray-800 flex items-center gap-2 flex-1">
        <Cog6ToothIcon class="w-5 h-5 text-blue-600" />
        Gestión
      </h1>
    </div>

    <!-- Tabs -->
    <!-- Con 8 pestañas no caben a 390 px: la fila se desliza de lado. -->
    <div class="flex gap-1 mb-4 bg-gray-100 rounded-xl p-1 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
      <button
        v-for="t in TABS" :key="t.valor"
        @click="tab = t.valor"
        :class="['flex-1 shrink-0 whitespace-nowrap px-2 text-xs sm:text-sm font-semibold rounded-lg py-2 transition-colors',
          tab === t.valor ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        {{ t.label }}
      </button>
    </div>

    <!-- Cómo se llama cada módulo en esta empresa -->
    <ModulosPanel v-if="tab === 'modulos'" />

    <!-- Lo que el asesor copia mientras atiende -->
    <HerramientasPanel v-if="tab === 'herramientas'" />

    <!-- Catálogos visuales: el PDF de diseño hoja por hoja, dentro del sistema -->
    <CatalogosPanel v-if="tab === 'catalogos'" />

    <!-- Lo que dicen los papeles que se firman o se entregan: anexo de
         garantías y orden de entrega -->
    <DocumentosPanel v-if="tab === 'documentos'" />

    <!-- Interruptores: cómo trabaja el sistema -->
    <AjustesPanel v-if="tab === 'ajustes'" />

    <!-- Bitácora de auditoría: quién creó, cambió o borró qué -->
    <AuditoriaPanel v-if="tab === 'auditoria'" />

    <template v-if="tab === 'roles'">
      <div class="flex items-center justify-between mb-3">
        <p class="text-xs text-gray-400">Los puestos de trabajo del negocio. Cada uno determina qué pantalla y qué permisos trae por defecto.</p>
        <button
          v-if="puedeTocarRoles"
          @click="abrirNuevoRol"
          class="flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold px-3 py-2 rounded-xl hover:bg-blue-700 transition-colors shadow-sm shrink-0"
        >
          <PlusIcon class="w-4 h-4" /> Nuevo
        </button>
      </div>

      <p v-if="!puedeTocarRoles" class="text-xs text-gray-500 bg-gray-100 rounded-xl px-3 py-2 mb-3">Los roles los crea y los cambia el super admin.</p>

      <div v-if="cargandoRoles" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <div v-else class="rejilla">
        <div v-for="r in rolesActivos" :key="r.id" class="bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="font-semibold text-sm text-gray-800 truncate">{{ r.nombre }}</p>
              <p class="text-xs text-gray-500 mt-0.5">
                {{ etiquetaArquetipo(r.arquetipo) }}<template v-if="r.usuarios_count"> · {{ r.usuarios_count }} {{ r.usuarios_count === 1 ? 'trabajador' : 'trabajadores' }}</template>
              </p>
              <p v-if="modulosDelRol(r).length" class="text-[11px] text-gray-400 mt-1">Trae: {{ modulosDelRol(r).map(nombreModulo).join(' · ') }}</p>
            </div>
            <div v-if="puedeTocarRoles" class="flex items-center gap-1 shrink-0">
              <button @click="abrirEditarRol(r)" class="p-1.5 text-gray-300 hover:text-blue-600 transition-colors" aria-label="Editar">
                <PencilSquareIcon class="w-4 h-4" />
              </button>
              <button @click="eliminarRolItem(r)" class="p-1.5 text-gray-300 hover:text-red-600 transition-colors" aria-label="Eliminar">
                <TrashIcon class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>

        <template v-if="rolesInactivos.length">
          <p class="col-span-full text-xs font-semibold text-gray-400 uppercase pt-2">Desactivados</p>
          <div v-for="r in rolesInactivos" :key="r.id" class="bg-gray-50 rounded-xl p-4 flex items-center justify-between gap-2">
            <p class="text-sm text-gray-500 truncate">{{ r.nombre }}</p>
            <button v-if="puedeTocarRoles" @click="reactivarRol(r)" class="text-xs font-semibold text-blue-600 hover:text-blue-700 shrink-0">Reactivar</button>
          </div>
        </template>
      </div>

      <!-- Nuevo / editar rol -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
        >
          <div v-if="mostrarFormRol" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarFormRol = false">
            <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
              <!-- bg-white sólido: bg-white/95 no tiene versión en modo oscuro. -->
              <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white rounded-t-3xl sm:rounded-t-2xl">
                <div class="flex items-center gap-2.5">
                  <div class="w-9 h-9 rounded-xl bg-blue-50 flex items-center justify-center shrink-0">
                    <UserGroupIcon class="w-5 h-5 text-blue-600" />
                  </div>
                  <p class="font-semibold text-gray-800">{{ editandoRol ? 'Editar rol' : 'Nuevo rol' }}</p>
                </div>
                <button @click="mostrarFormRol = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors">
                  <XMarkIcon class="w-5 h-5" />
                </button>
              </div>

              <div class="p-5 space-y-4">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Nombre *</label>
                  <input v-model="formRol.nombre" placeholder="Bodeguero" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Se comporta como</label>
                  <select
                    v-model="formRol.arquetipo"
                    @change="alCambiarTipoDeRol"
                    :disabled="!!editandoRol"
                    class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow disabled:bg-gray-50 disabled:text-gray-400"
                  >
                    <option v-for="a in ARQUETIPOS.filter(x => editandoRol || x.valor !== 'despachador')" :key="a.valor" :value="a.valor">{{ a.etiqueta }}</option>
                  </select>
                  <p class="text-[11px] text-gray-400 mt-1">
                    {{ editandoRol ? 'No se puede cambiar después de creado.' : 'Define el cálculo de bonificaciones, caja y demás — elige el que más se parezca al puesto real.' }}
                  </p>
                </div>
                <div>
                  <p class="block text-xs font-semibold text-gray-500 mb-1.5">Módulos que trae</p>
                  <p class="text-xs text-gray-500 mb-2">
                    Al crear un trabajador con este rol arranca con esto. En su ficha se le puede agregar o quitar
                    lo que sea, solo a él.
                  </p>
                  <ListaDeModulos :form="formRol.modulos" :rol="{ arquetipo: formRol.arquetipo }" para-rol />
                </div>
              </div>

              <div class="flex gap-2.5 p-5 pt-2">
                <button @click="mostrarFormRol = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 active:bg-gray-300 transition-colors">Cancelar</button>
                <button
                  @click="guardarRol"
                  :disabled="guardandoRol"
                  class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 active:bg-blue-800 transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-1.5"
                >
                  <IconoS v-if="guardandoRol" class="w-3.5 h-3.5 text-white" />
                  {{ guardandoRol ? 'Guardando...' : 'Guardar' }}
                </button>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </template>

    <template v-if="tab === 'tiendas'">
      <div class="flex items-center justify-between mb-3">
        <p class="text-xs text-gray-400">Crea, edita o desactiva las tiendas del negocio.</p>
        <button
          @click="abrirNueva"
          class="flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold px-3 py-2 rounded-xl hover:bg-blue-700 transition-colors shadow-sm shrink-0"
        >
          <PlusIcon class="w-4 h-4" /> Nueva
        </button>
      </div>

      <div v-if="cargando" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <div v-else class="rejilla">
        <div v-for="t in activas" :key="t.id" class="bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="font-semibold text-sm text-gray-800 truncate flex items-center gap-1.5">
                {{ t.nombre }}
                <span v-if="t.es_fabrica" class="text-[10px] font-bold text-amber-700 bg-amber-100 px-1.5 py-0.5 rounded-full">FÁBRICA</span>
                <span v-if="t.es_independientes" class="text-[10px] font-bold text-purple-700 bg-purple-100 px-1.5 py-0.5 rounded-full">INDEPENDIENTES</span>
              </p>
              <p v-if="t.visible_publico && !t.es_fabrica && !t.es_independientes" class="text-xs text-blue-600 mt-0.5">
                Al cliente: {{ t.nombre_publico || t.nombre }}<template v-if="t.horario"> · horario propio</template>
              </p>
              <p v-if="t.grupo_secuencia" class="text-xs text-gray-500 mt-0.5">Numera con: {{ etiquetaZona(t.grupo_secuencia) }}</p>
              <p v-if="t.ciudad" class="text-xs text-gray-500 flex items-center gap-1 mt-0.5">
                <MapPinIcon class="w-3.5 h-3.5 text-gray-300" /> {{ t.ciudad }}
              </p>
              <p v-if="t.telefono" class="text-xs text-gray-500 flex items-center gap-1 mt-0.5">
                <PhoneIcon class="w-3.5 h-3.5 text-gray-300" /> {{ t.telefono }}
              </p>
            </div>
            <div class="flex items-center gap-1 shrink-0">
              <button
                v-if="!t.es_fabrica && !t.es_independientes" @click="cerrandoTienda = t"
                class="px-2 py-1 text-xs font-semibold text-amber-700 hover:bg-amber-50 rounded-lg transition-colors"
              >Cerrar</button>
              <button @click="abrirEditar(t)" class="p-1.5 text-gray-300 hover:text-blue-600 transition-colors" aria-label="Editar">
                <PencilSquareIcon class="w-4 h-4" />
              </button>
              <button @click="eliminar(t)" class="p-1.5 text-gray-300 hover:text-red-600 transition-colors" aria-label="Eliminar">
                <TrashIcon class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>

        <template v-if="inactivas.length">
          <p class="col-span-full text-xs font-semibold text-gray-400 uppercase pt-2">Desactivadas</p>
          <div v-for="t in inactivas" :key="t.id" class="bg-gray-50 rounded-xl p-4 flex items-center justify-between gap-2">
            <p class="text-sm text-gray-500 truncate">{{ t.nombre }}</p>
            <button @click="reactivar(t)" class="text-xs font-semibold text-blue-600 hover:text-blue-700 shrink-0">Reactivar</button>
          </div>
        </template>
      </div>

      <!-- Cerrar una tienda: a dónde pasa su gente, el stock y las órdenes -->
      <CerrarTiendaModal :tienda="cerrandoTienda" @close="cerrandoTienda = null" @cerrada="cerrandoTienda = null; cargarTiendas()" />

      <!-- Nueva / editar tienda -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
        >
          <div v-if="mostrarForm" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="cerrarForm">
            <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
              <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
                <div class="flex items-center gap-2.5">
                  <div class="w-9 h-9 rounded-xl bg-blue-50 flex items-center justify-center shrink-0">
                    <BuildingStorefrontIcon class="w-5 h-5 text-blue-600" />
                  </div>
                  <p class="font-semibold text-gray-800">{{ editando ? 'Editar tienda' : 'Nueva tienda' }}</p>
                </div>
                <button @click="cerrarForm" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors">
                  <XMarkIcon class="w-5 h-5" />
                </button>
              </div>

              <div class="p-5 space-y-4">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Nombre *</label>
                  <input v-model="form.nombre" placeholder="Tienda Centro" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1.5">Ciudad</label>
                    <input v-model="form.ciudad" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1.5">Teléfono</label>
                    <input v-model="form.telefono" inputmode="numeric" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                  </div>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Dirección</label>
                  <input v-model="form.direccion" placeholder="Opcional" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>

                <!-- Consecutivo de las órdenes. Las tiendas que comparten uno
                     cuentan juntas: la venta 101 de una, la 102 de la otra. -->
                <div class="rounded-xl border border-gray-200 p-3 space-y-2">
                  <div>
                    <p class="text-sm font-medium text-gray-800">Número de las órdenes</p>
                    <p class="text-xs text-gray-500 mt-0.5">Las tiendas con el mismo consecutivo siguen la misma cuenta. Las restauraciones (R) y las FV2 llevan la suya aparte.</p>
                  </div>
                  <div class="flex flex-wrap gap-1.5">
                    <button
                      v-for="z in zonasExistentes" :key="z" type="button"
                      @click="form.grupo_secuencia = z; escribiendoZona = false"
                      :class="zonaEscrita === z ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'"
                      class="rounded-full px-3 py-1.5 text-xs font-semibold transition-colors"
                    >{{ etiquetaZona(z) }}</button>
                    <button
                      type="button" @click="escribiendoZona = true; if (!zonaNueva) form.grupo_secuencia = ''"
                      :class="escribiendoZona || zonaNueva ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'"
                      class="rounded-full px-3 py-1.5 text-xs font-semibold transition-colors"
                    >Uno nuevo…</button>
                  </div>
                  <input
                    v-if="escribiendoZona || zonaNueva" v-model="form.grupo_secuencia" maxlength="30" placeholder="Ej. Manizales"
                    class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow"
                  />
                  <p v-if="zonaEscrita && !zonaNueva && tiendasDeZona(zonaEscrita).length" class="text-xs text-gray-500">
                    Sigue la cuenta de: {{ tiendasDeZona(zonaEscrita).join(', ') }}.
                  </p>
                  <p v-else-if="zonaNueva" class="text-xs text-gray-500">Empieza su propia cuenta desde el 1.</p>
                  <p v-else-if="!zonaEscrita" class="text-xs text-gray-500">Sin escoger, numera con el consecutivo por defecto.</p>
                  <p v-if="zonaCambio" class="text-xs text-amber-700 bg-amber-50 rounded-lg px-2.5 py-2">
                    Las órdenes nuevas de esta tienda van a tomar el número de otra cuenta. Las que ya tienen número no cambian.
                  </p>
                </div>

                <!-- Lo que se le dice al cliente: Herramientas y los agentes de
                     chat lo leen de aquí. El teléfono es interno: no sale. -->
                <div class="rounded-xl border border-gray-200 p-3 space-y-3">
                  <div class="flex items-start gap-3">
                    <input id="visible_publico" type="checkbox" v-model="form.visible_publico" class="mt-0.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
                    <div>
                      <label for="visible_publico" class="text-sm font-medium text-gray-800 cursor-pointer">El cliente la puede visitar</label>
                      <p class="text-xs text-gray-500 mt-0.5">Sale en Herramientas → Sedes y los agentes de chat la ofrecen. Apágalo en la fábrica, la tienda virtual, ferias e independientes. El teléfono no se le da al cliente.</p>
                    </div>
                  </div>

                  <template v-if="form.visible_publico">
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1.5">Cómo se le dice al cliente</label>
                      <input v-model="form.nombre_publico" maxlength="80" :placeholder="form.nombre || 'Av. Bolívar'" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1.5">Enlace de Google Maps</label>
                      <input v-model="form.maps_url" type="url" inputmode="url" placeholder="https://maps.app.goo.gl/… (opcional)" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                      <p class="text-xs text-gray-400 mt-1">Sin enlace, se busca la dirección en el mapa.</p>
                    </div>

                    <div class="space-y-2">
                      <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer select-none">
                        <input type="checkbox" :checked="!!form.horario" @change="form.horario = $event.target.checked ? copiaHorario(null) : null" class="rounded border-gray-300 text-blue-600" />
                        Abre con un horario distinto del general
                      </label>
                      <p v-if="!form.horario" class="text-xs text-gray-400">Usa el horario de Gestión → Ajustes.</p>
                      <EditorHorario v-else v-model="form.horario" />
                    </div>
                  </template>
                </div>

                <div class="flex items-start gap-3 py-1 px-3 bg-amber-50 border border-amber-200 rounded-xl">
                  <input id="es_fabrica" type="checkbox" v-model="form.es_fabrica" class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                  <div>
                    <label for="es_fabrica" class="text-sm font-medium text-gray-800 cursor-pointer">Es la fábrica</label>
                    <p class="text-xs text-gray-600 mt-0.5">Es el sitio que usa el módulo de Reserva. Solo puede haber una: al marcar esta, la que era fábrica deja de serlo.</p>
                  </div>
                </div>

                <div class="flex items-start gap-3 py-1 px-3 bg-purple-50 border border-purple-200 rounded-xl">
                  <input id="es_independientes" type="checkbox" v-model="form.es_independientes" class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500" />
                  <div>
                    <label for="es_independientes" class="text-sm font-medium text-gray-800 cursor-pointer">Sede de independientes</label>
                    <p class="text-xs text-gray-600 mt-0.5">Es donde cuelgan las órdenes de los vendedores independientes. También debe haber solo una.</p>
                  </div>
                </div>
              </div>

              <div class="flex gap-2.5 p-5 pt-2">
                <button @click="cerrarForm" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 active:bg-gray-300 transition-colors">Cancelar</button>
                <button
                  @click="guardar"
                  :disabled="guardando"
                  class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 active:bg-blue-800 transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-1.5"
                >
                  <IconoS v-if="guardando" class="w-3.5 h-3.5 text-white" />
                  {{ guardando ? 'Guardando...' : 'Guardar' }}
                </button>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </template>

  </div>
</template>
