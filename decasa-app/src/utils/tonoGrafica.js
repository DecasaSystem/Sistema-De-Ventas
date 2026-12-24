/**
 * Los azules hondos de las gráficas se pierden sobre el fondo oscuro. Se
 * escribe siempre el tono de día y aquí sale el de noche cuando toca.
 */
const DE_NOCHE = { '#1f3153': '#c3d0e6', '#114f83': '#3f86bd' }

export function tono(color) {
  return document.documentElement.classList.contains('dark') ? DE_NOCHE[color] ?? color : color
}
