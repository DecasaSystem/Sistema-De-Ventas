import { createApp } from 'vue'
import { createPinia } from 'pinia'
import '@/assets/main.css'
import '@/plugins/echo'

import App from './App.vue'
import router from './router'
import AppSpinner from '@/components/common/AppSpinner.vue'

import { instalarRegistroErrores } from '@/utils/registroErrores'
import { instalarClicSinArrastre } from '@/utils/clicSinArrastre'
import { instalarEnlacesSeguros } from '@/utils/enlaceSeguro'
import { vNumero } from '@/utils/soloNumeros'

// Seleccionar texto en un modal y soltar el mouse afuera ya no lo cierra.
instalarClicSinArrastre()
// Un enlace guardado con javascript: o data: no se abre (utils/enlaceSeguro.js).
instalarEnlacesSeguros()

const app = createApp(App)

app.use(createPinia())
app.use(router)
// Lo que falla en el celular llega al log del servidor ("[front]" en Render).
instalarRegistroErrores(app, router)
app.component('AppSpinner', AppSpinner)
// Teclado numérico y sin letras en los campos de números (utils/soloNumeros.js).
app.directive('numero', vNumero)

app.mount('#app')

if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js')
      .then((reg) => console.info('[PWA] Service worker registrado', reg.scope))
      .catch((err) => console.warn('[PWA] Error al registrar service worker:', err))
  })
}
