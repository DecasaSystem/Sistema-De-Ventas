<script setup>
/**
 * Qué es el programa, para quien llega sin cuenta. Google pide una página de
 * inicio pública que lo explique y enlace la política de privacidad.
 */
const PARTES = [
  ['Ventas', 'Cotizaciones, órdenes, pagos y firma del cliente.'],
  ['Inventario y taller', 'Lo que hay en cada tienda, lo que se está fabricando y en qué va.'],
  ['Entregas', 'Rutas, comprobantes y garantías.'],
  ['Administración', 'Caja, compras, nómina, bonificaciones y reportes.'],
]
</script>

<template>
  <div class="min-h-screen bg-gray-50 px-4 py-8">
    <main class="max-w-2xl mx-auto space-y-6">
      <img src="/sodege_logo.png" alt="" class="logo-app h-20 w-auto object-contain" />
      <div class="space-y-2">
        <h1 class="text-2xl font-bold text-gray-900">SODEGE</h1>
        <p class="text-gray-700 leading-relaxed">
          Es el programa con el que una empresa que fabrica y vende lleva su trabajo de cada día, desde la cotización hasta la entrega.
          Lo usan sus trabajadores, cada uno con su cuenta.
        </p>
      </div>
      <dl class="divide-y divide-gray-200 border-y border-gray-200">
        <div v-for="[nombre, que] in PARTES" :key="nombre" class="py-3 sm:flex sm:gap-6">
          <dt class="font-semibold text-gray-900 sm:w-48 shrink-0">{{ nombre }}</dt>
          <dd class="text-sm text-gray-700 leading-relaxed">{{ que }}</dd>
        </div>
      </dl>
      <div class="space-y-2">
        <h2 class="text-lg font-bold text-gray-900">Entrar con Google</h2>
        <p class="text-sm text-gray-700 leading-relaxed">
          Las cuentas las crea la empresa. Quien ya tiene una puede entrar con su cuenta de Google: SODEGE solo usa el correo y el
          identificador de esa cuenta para saber quién es. No lee correos, contactos ni archivos.
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
        <RouterLink :to="{ name: 'login' }" class="bg-blue-600 text-white rounded-lg px-6 py-2.5 text-sm font-semibold hover:bg-blue-700">Entrar</RouterLink>
        <RouterLink :to="{ name: 'privacidad' }" class="text-sm font-semibold text-blue-600 py-2">Política de privacidad</RouterLink>
      </div>
    </main>
  </div>
</template>
