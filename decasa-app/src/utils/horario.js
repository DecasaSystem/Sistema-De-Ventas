// El horario de atención como lo guarda el servidor (App\Support\SedesYHorario).
// Lo mismo que revisa el servidor, para decirlo antes de guardar.

export const GRUPOS_HORARIO = ['lunes_a_viernes', 'sabado', 'domingo']

/** Un horario para empezar a editar cuando todavía no hay ninguno. */
export const horarioDeEntrada = () => ({
  lunes_a_viernes: { abre: '08:00', cierra: '17:00', ultima_cita: '16:00' },
  sabado:          { abre: '08:00', cierra: '12:00', ultima_cita: '11:00' },
  domingo:         null,
  cerrado_en_festivos: true,
})

/** Copia editable (las horas vacías como '' para los <input type="time">). */
export function copiaHorario(h) {
  const base = h ?? horarioDeEntrada()
  const out = { cerrado_en_festivos: base.cerrado_en_festivos !== false }
  for (const g of GRUPOS_HORARIO) {
    out[g] = base[g] ? { abre: base[g].abre ?? '', cierra: base[g].cierra ?? '', ultima_cita: base[g].ultima_cita ?? '' } : null
  }
  return out
}

/** Para mandar: la última cita vacía va como null. */
export function horarioParaGuardar(h) {
  const out = { cerrado_en_festivos: h.cerrado_en_festivos !== false }
  for (const g of GRUPOS_HORARIO) {
    out[g] = h[g] ? { abre: h[g].abre, cierra: h[g].cierra, ultima_cita: h[g].ultima_cita || null } : null
  }
  return out
}

export function problemaDia(dia) {
  if (!dia) return ''
  if (!dia.abre || !dia.cierra) return 'Falta la hora de abrir o de cerrar.'
  if (dia.cierra <= dia.abre) return 'El cierre tiene que ser después de abrir.'
  if (dia.ultima_cita && (dia.ultima_cita < dia.abre || dia.ultima_cita >= dia.cierra)) {
    return 'La última cita tiene que quedar entre la apertura y el cierre.'
  }
  return ''
}

export const horarioValido = (h) => !!h && GRUPOS_HORARIO.every(g => !problemaDia(h[g]))

/** "16:35" → "4:35 pm" */
export function horaLegible(hhmm) {
  if (!hhmm) return ''
  const [h, m] = hhmm.split(':').map(Number)
  return `${h % 12 === 0 ? 12 : h % 12}:${String(m).padStart(2, '0')} ${h >= 12 ? 'pm' : 'am'}`
}

const CORTO = { lunes_a_viernes: 'L–V', sabado: 'Sáb', domingo: 'Dom' }

/** Una línea para mostrar: "L–V 8:00 am–5:00 pm · Sáb 8:00 am–12:00 pm · Dom cerrado". */
export function resumenHorario(h) {
  if (!h) return ''
  return GRUPOS_HORARIO
    .map(g => `${CORTO[g]} ${h[g] ? `${horaLegible(h[g].abre)}–${horaLegible(h[g].cierra)}` : 'cerrado'}`)
    .join(' · ')
}
