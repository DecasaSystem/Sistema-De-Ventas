import api from '@/api'
import { SEGUNDOS_MAXIMOS } from './video'

/**
 * Recortar, comprimir y subir un video corto (bocetos, garantías).
 *
 * 1. El celular recorta el tramo escogido y lo baja a 720p (~1 Mbps) con su
 *    propio codificador (WebCodecs, librería Mediabunny). 30 s quedan en unos
 *    4 MB en vez de los 50–100 MB que saca la cámara.
 * 2. Se sube DIRECTO a Cloudinary con un permiso firmado por el servidor
 *    (POST /upload/firma-video): el video nunca pasa por Render.
 * 3. Cloudinary, al recibirlo, vuelve a aplicar el tope (tramo, 720p, MP4):
 *    si el celular no pudo comprimir (navegador viejo, iPhone sin el
 *    codificador), se sube el original y el recorte lo hace Cloudinary. Gasta
 *    más datos, pero funciona igual.
 */

/** Lo más pesado que se sube sin comprimir (el plan gratis de Cloudinary no recibe más de 100 MB). */
export const MB_MAXIMOS_SIN_COMPRIMIR = 95

const LADO_MAXIMO = 1280
const BITS_VIDEO = 1_000_000
const BITS_AUDIO = 64_000

const par = (n) => Math.max(2, Math.round(n / 2) * 2)

/**
 * Recorta y comprime en el aparato. Devuelve el MP4 (Blob) o null si este
 * navegador no puede (en ese caso se sube el original y recorta Cloudinary).
 *
 * @param {File} archivo
 * @param {{ inicio: number, fin: number, onProgreso?: (p: number) => void }} opts
 */
export async function comprimirVideo(archivo, { inicio, fin, onProgreso } = {}) {
  if (typeof window === 'undefined' || typeof window.VideoEncoder === 'undefined') return null
  let input
  try {
    // La librería solo se baja cuando alguien sube un video (~250 KB comprimida).
    const mb = await import('mediabunny')
    input = new mb.Input({ source: new mb.BlobSource(archivo), formats: mb.ALL_FORMATS })
    const pista = await input.getPrimaryVideoTrack()
    if (!pista) return null

    const ancho = pista.displayWidth, alto = pista.displayHeight
    const escala = Math.min(1, LADO_MAXIMO / Math.max(ancho, alto))
    const video = {
      width: par(ancho * escala),
      height: par(alto * escala),
      fit: 'contain',
      bitrate: BITS_VIDEO,
      frameRate: 30,
      forceTranscode: true,
    }
    if (await mb.canEncodeVideo('avc', { width: video.width, height: video.height })) video.codec = 'avc'

    const output = new mb.Output({
      format: new mb.Mp4OutputFormat({ fastStart: 'in-memory' }),
      target: new mb.BufferTarget(),
    })
    const conversion = await mb.Conversion.init({
      input,
      output,
      trim: { start: inicio, end: fin },
      video,
      audio: { bitrate: BITS_AUDIO, numberOfChannels: 1 },
      showWarnings: false,
    })
    // Sin la pista de video no sirve; sin el audio sí (mejor un video mudo que nada).
    if (!conversion.isValid || conversion.discardedTracks.some(d => d.track.type === 'video')) return null

    conversion.onProgress = (p) => onProgreso?.(p)
    await conversion.execute()
    const buffer = output.target.buffer
    return buffer ? new Blob([buffer], { type: 'video/mp4' }) : null
  } catch (e) {
    console.warn('[comprimirVideo] Se sube el original:', e?.message ?? e)
    return null
  } finally {
    input?.dispose?.()
  }
}

/**
 * Sube el video directo a Cloudinary y devuelve su enlace.
 *
 * @param {Blob} archivo  el MP4 ya recortado, o el original
 * @param {{ carpeta: string, inicio: number, fin: number, onProgreso?: (p: number) => void }} opts
 *   inicio/fin: el tramo dentro de `archivo` (0 y su duración si ya se recortó).
 */
export async function subirVideo(archivo, { carpeta, inicio, fin, onProgreso } = {}) {
  const { data } = await api.post('/upload/firma-video', {
    folder: carpeta,
    inicio: Math.max(0, inicio),
    fin: Math.min(fin, inicio + SEGUNDOS_MAXIMOS),
  })

  const fd = new FormData()
  for (const [k, v] of Object.entries(data.campos)) fd.append(k, v)
  fd.append('file', archivo, 'video.mp4')

  // XMLHttpRequest y no axios: se necesita el avance de la subida y no se
  // debe mandar el token de la sesión a Cloudinary.
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', data.url_subida)
    xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgreso?.(e.loaded / e.total) }
    xhr.onload = () => {
      let r = null
      try { r = JSON.parse(xhr.responseText) } catch { /* respuesta rara */ }
      if (xhr.status >= 200 && xhr.status < 300 && r?.secure_url) resolve(r.secure_url)
      else reject(new Error(r?.error?.message ? `Cloudinary: ${r.error.message}` : 'No se pudo subir el video.'))
    }
    xhr.onerror = () => reject(new Error('Sin conexión: no se pudo subir el video.'))
    xhr.send(fd)
  })
}
