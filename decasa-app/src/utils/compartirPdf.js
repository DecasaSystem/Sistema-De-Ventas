/**
 * Un PDF que llegó del servidor (blob): en el celular abre la hoja de compartir
 * (WhatsApp, correo…); si no se puede, se descarga.
 */
export async function compartirOBajarPdf(blob, nombre) {
  const archivo = new File([blob], nombre, { type: 'application/pdf' })
  if (navigator.canShare?.({ files: [archivo] })) {
    try {
      await navigator.share({ files: [archivo], title: nombre.replace(/\.pdf$/i, '') })
      return
    } catch (e) {
      // La persona cerró la hoja: no se descarga encima.
      if (e?.name === 'AbortError') return
    }
  }
  descargarPdf(blob, nombre)
}

/** Baja el PDF de una, sin preguntar: para un botón que dice "Descargar". */
export function descargarPdf(blob, nombre) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = nombre
  document.body.appendChild(a)
  a.click()
  a.remove()
  // Con tiempo de sobra: un celular lento todavía lo está guardando al segundo.
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}
