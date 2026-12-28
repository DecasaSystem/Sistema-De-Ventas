<script>
// Fuera del setup: se arma una sola vez al abrir el programa, no cada vez que se
// pasa de la entrada a "olvidé mi contraseña" y de vuelta.
let yaSeArmo = false
</script>

<script setup>
/**
 * La S de SODEGE en sus cinco placas, para verla muy grande: la imagen del logo
 * trae los dibujitos de los módulos y ampliada se ve borrosa. Los colores van a
 * mano porque es la marca: iguales en claro y en oscuro.
 */
const armar = !yaSeArmo
yaSeArmo = true
</script>

<template>
  <svg viewBox="28 38 306 458" aria-hidden="true" :class="{ armar }">
    <defs>
      <linearGradient id="placa-a" x1="0" y1="0" x2="1" y2="1"><stop offset=".12" stop-color="#0c2f78" /><stop offset=".75" stop-color="#1457e0" /></linearGradient>
      <linearGradient id="placa-b" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2f8dff" /><stop offset="1" stop-color="#0f63f0" /></linearGradient>
      <linearGradient id="placa-c" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2478ff" /><stop offset="1" stop-color="#0d3c9e" /></linearGradient>
      <linearGradient id="placa-d" x1="0" y1="0" x2=".7" y2="1"><stop offset="0" stop-color="#12449f" /><stop offset="1" stop-color="#0b2a68" /></linearGradient>
      <linearGradient id="placa-e" x1="0" y1="0" x2=".4" y2="1"><stop offset="0" stop-color="#1a5cf0" /><stop offset="1" stop-color="#0e3a9c" /></linearGradient>
    </defs>
    <path style="--x:-46px; --y:-18px; --t:0ms"   fill="url(#placa-a)" d="M30 118Q30 108 39 103L163 44Q174 39 174 50V122Q174 128 168 131L118 160L325 262Q331 265 331 272V363L192 292Q191 279 178 271L30 195Z" />
    <path style="--x:40px;  --y:-34px; --t:70ms"  fill="url(#placa-b)" d="M180 47Q180 39 188 43L322 102Q331 107 331 117V192Q331 210 315 203L186 138Q180 135 180 128Z" />
    <path style="--x:-44px; --y:16px;  --t:140ms" fill="url(#placa-c)" d="M30 199L175 273Q187 281 175 289L112 324Q105 328 98 324L36 292Q30 289 30 282Z" />
    <path style="--x:-34px; --y:36px;  --t:210ms" fill="url(#placa-d)" d="M30 352Q30 334 47 340L163 398Q170 402 170 410V494L39 432Q30 428 30 418Z" />
    <path style="--x:40px;  --y:34px;  --t:280ms" fill="url(#placa-e)" d="M177 409Q177 402 183 399L272 347Q278 343 285 347L325 367Q331 370 331 377V415Q331 425 322 430L194 491Q177 498 177 482Z" />
  </svg>
</template>

<style scoped>
@media (prefers-reduced-motion: no-preference) {
  .armar path { animation: encaja 620ms cubic-bezier(.2, .8, .2, 1) var(--t) backwards; }
}
@keyframes encaja {
  from { transform: translate(var(--x), var(--y)); opacity: 0; }
}
</style>
