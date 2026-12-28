<script setup>
/**
 * El marco de las pantallas de antes de entrar: entrada, olvidé mi contraseña,
 * contraseña nueva e invitación. En el celular la marca va arriba y lo que se
 * hace, en una hoja debajo; en el computador, una al lado de la otra.
 */
import PlacasMarca from './PlacasMarca.vue'

defineProps({ titulo: { type: String, default: '' }, texto: { type: String, default: '' } })
</script>

<template>
  <div class="min-h-dvh flex flex-col lg:flex-row bg-white">
    <div class="marca relative overflow-hidden shrink-0 h-52 lg:h-auto lg:w-[52%]">
      <PlacasMarca class="placas" />
      <div class="absolute left-6 bottom-12 lg:left-12 lg:bottom-12">
        <p class="nombre text-3xl lg:text-5xl font-bold tracking-tight">SODEGE</p>
        <p class="lema text-sm lg:text-base mt-1">Software de Gestión Empresarial</p>
      </div>
    </div>

    <div class="relative flex-1 flex flex-col bg-white rounded-t-3xl lg:rounded-none -mt-6 lg:mt-0 px-6 lg:px-12 pt-8 pb-6">
      <div class="w-full max-w-sm mx-auto lg:my-auto">
        <h1 v-if="titulo" class="text-2xl font-bold text-gray-900 text-balance">{{ titulo }}</h1>
        <p v-if="texto" class="mt-1.5 text-base text-gray-600">{{ texto }}</p>
        <div :class="titulo ? 'mt-6' : ''"><slot /></div>
      </div>
      <p class="mt-auto lg:mt-0 pt-8 flex justify-center gap-6 text-sm text-gray-500">
        <RouterLink :to="{ name: 'que-es-sodege' }" class="py-1 hover:text-blue-600">Qué es SODEGE</RouterLink>
        <RouterLink :to="{ name: 'privacidad' }" class="py-1 hover:text-blue-600">Política de privacidad</RouterLink>
      </p>
    </div>
  </div>
</template>

<style scoped>
/* La marca no cambia en modo oscuro: por eso los colores van a mano. */
.marca  { background: #08204f; }
.nombre { color: #fff; }
.lema   { color: #cfe0ff; }
.placas { position: absolute; height: 16rem; right: -2.75rem; top: -2.75rem; }
@media (min-width: 1024px) {
  .placas { height: 94vh; right: -7vh; top: -15vh; }
}
</style>
