// La paleta de SODEGE: un solo sitio para todos los colores del sistema.
// Después de cambiar algo aquí: `node scripts/generar-tema.mjs` (los .css
// tema.css y modo-oscuro.css no se editan a mano).
//
// Por qué así (usuario, 2026-12-23: "azul y blanco; el rojo está bien, pero hay
// momentos donde me salen amarillos, verdes, morados, no sé qué"): la app usaba
// 16 familias de color de Tailwind, cada pantalla las que quiso. En vez de
// reescribir miles de clases, cada familia apunta a uno de los tonos de
// abajo. Una pantalla nueva que ponga `bg-purple-100` sale igual en azul.
//
//   azul     la marca y la acción (botón principal, enlaces, lo escogido)
//   marino   segundo énfasis: otra categoría, algo que pide cuidado
//   celeste  lo positivo: listo, pagado, llegó (antes verde)
//   rojo     problema, atraso, borrar, lo que se debe. Nada más.
//   ocre     "falta algo", SOLO en la letra: nunca de fondo
//   gris     frío, tirando a azul; el texto suave se oscureció para que se lea

const azul = { 50: '#eff6ff', 100: '#dbeafe', 200: '#bfdbfe', 300: '#93c5fd', 400: '#60a5fa', 500: '#3b82f6', 600: '#2563eb', 700: '#1d4ed8', 800: '#1e40af', 900: '#1e3a8a', 950: '#172554' }
const marino = { 50: '#f1f4f9', 100: '#e1e8f2', 200: '#c8d4e6', 300: '#a3b6d2', 400: '#7890b6', 500: '#50699a', 600: '#34507f', 700: '#283f68', 800: '#1f3153', 900: '#182743', 950: '#0f1a30' }
const celeste = { 50: '#eef6fd', 100: '#d9eafa', 200: '#b7d7f4', 300: '#84bbea', 400: '#479bdc', 500: '#1f7dc4', 600: '#1263a3', 700: '#114f83', 800: '#13426b', 900: '#143858', 950: '#0d243a' }
const rojo = { 50: '#fef3f2', 100: '#fee4e2', 200: '#fecdca', 300: '#fda29b', 400: '#f87168', 500: '#ec4236', 600: '#d42c20', 700: '#b02118', 800: '#911f18', 900: '#79201a', 950: '#430c08' }
const ocre = { 50: '#fbf6ec', 100: '#f5e9d2', 200: '#ecd5a8', 300: '#e3c07f', 400: '#cf9f4a', 500: '#a87420', 600: '#8a5b0f', 700: '#754c0d', 800: '#5f3e0d', 900: '#4b320d', 950: '#2b1c06' }
const gris = { 50: '#f4f7fb', 100: '#eaeff6', 200: '#d9e1ec', 300: '#c1ccda', 400: '#94a1b3', 500: '#66748a', 600: '#4a576a', 700: '#354154', 800: '#1f2a3b', 900: '#121b2a', 950: '#0a111c' }

/** Familia de Tailwind → tono del sistema. */
export const FAMILIAS = {
  blue: azul,
  indigo: marino, violet: marino, purple: marino, fuchsia: marino, pink: marino, rose: marino,
  green: celeste, emerald: celeste, lime: celeste, teal: celeste, cyan: celeste, sky: celeste,
  red: rojo,
  amber: ocre, orange: ocre, yellow: ocre,
  gray: gris, slate: gris, zinc: gris, neutral: gris, stone: gris,
}

/**
 * Lo que cambia según DÓNDE va el color (Tailwind 4 mira primero
 * --background-color-*, --border-color-*, --text-color-* y luego --color-*).
 */
const PASOS = (r, pasos) => Object.fromEntries(pasos.map((p) => [p, r[p]]))
const OCRE_FONDO = { ...PASOS(marino, [500, 600, 700, 800, 900]), 50: '#f5f7fb', 100: '#e9eef5', 200: '#d9e1ec', 300: '#c1ccda', 400: marino[400] }
const OCRE_BORDE = { ...PASOS(marino, [400, 500, 600, 700]), 50: gris[100], 100: gris[200], 200: gris[200], 300: gris[300] }
// Un botón verde era "hacer" (pagar, aceptar, Excel): es el botón principal.
const VERDE_BOTON = { 500: azul[600], 600: azul[600], 700: azul[700], 800: azul[800] }
// Letra y números chiquitos sobre blanco: 400 ≥ 4,7:1 (antes 2,5:1).
const GRIS_TEXTO = { 300: '#a3afbf', 400: '#66748a', 500: '#536176' }

export const POR_USO = {
  'background-color': {
    amber: OCRE_FONDO, orange: OCRE_FONDO, yellow: OCRE_FONDO,
    green: VERDE_BOTON, emerald: VERDE_BOTON, teal: VERDE_BOTON,
  },
  'border-color': {
    amber: OCRE_BORDE, orange: OCRE_BORDE, yellow: OCRE_BORDE,
    green: PASOS(azul, [600, 700]), emerald: PASOS(azul, [600, 700]), teal: PASOS(azul, [600, 700]),
  },
  'ring-color': {
    amber: PASOS(azul, [300, 400, 500]), orange: PASOS(azul, [300, 400, 500]), yellow: PASOS(azul, [300, 400, 500]),
    green: PASOS(azul, [300, 400, 500, 600]), emerald: PASOS(azul, [300, 400, 500, 600]),
    purple: PASOS(azul, [300, 400, 500]), violet: PASOS(azul, [300, 400, 500]), indigo: PASOS(azul, [300, 400, 500]),
  },
  'text-color': { gray: GRIS_TEXTO },
}

/** En oscuro el tinte del ocre también es neutro (gris azulado), no mostaza. */
export const TINTE_OSCURO = { amber: '#94a3b8', orange: '#94a3b8', yellow: '#94a3b8' }
