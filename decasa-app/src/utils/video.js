/**
 * Videos cortos adjuntos (bocetos, garantías). Pedido del usuario (2026-12-02):
 * "videos que no pesen mucho, comprimidos y de ciertos segundos", recortados
 * antes de subir como en WhatsApp. El servidor repite el tope
 * (App\Support\VideosCloudinary).
 *
 * El enlace del video vive en las mismas listas de fotos. Donde la app pinta
 * una foto con <img>, `miniatura(url)` da un cuadro del video en JPG (Cloudinary
 * lo saca cambiando el enlace) y el visor lo reproduce.
 */

/** Segundos que puede durar un video (el servidor dice lo mismo). */
export const SEGUNDOS_MAXIMOS = 30

/** ¿El enlace (o el archivo) es un video? */
export function esVideo(url) {
  if (!url) return false
  if (typeof url !== 'string') return (url.type ?? '').startsWith('video/')
  const limpio = url.split('?')[0].split('#')[0].toLowerCase()
  return limpio.includes('/video/upload/') || /\.(mp4|mov|webm|m4v|3gp)$/.test(limpio)
}

/** Un cuadro del video en JPG para pintarlo con <img>. Una foto pasa tal cual. */
export function miniatura(url, ancho = 400) {
  if (!esVideo(url) || !url.includes('res.cloudinary.com') || !url.includes('/video/upload/')) return url
  const [antes, despues] = url.split('/video/upload/')
  const sinExt = despues.split('?')[0].replace(/\.[a-z0-9]{2,4}$/i, '')
  return `${antes}/video/upload/so_0,w_${ancho},c_limit,q_auto/${sinExt}.jpg`
}

/** "0:07", "1:05" */
export function duracionTexto(segundos) {
  const s = Math.max(0, Math.round(segundos || 0))
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}
