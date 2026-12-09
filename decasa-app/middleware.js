/**
 * Vista previa de los enlaces de catálogo (Vercel Routing Middleware).
 *
 * Cuando Elena (o un vendedor) manda un enlace de catálogo por Instagram o WhatsApp,
 * la app de mensajería visita la página para armar la tarjeta de vista previa. Ese
 * robot no ejecuta la app: lee el index.html tal cual, que dice "SODEGE" (la marca de
 * este sistema). El cliente veía una marca desconocida en medio de una conversación
 * con la tienda (caso real, 2026-12-10).
 *
 * Aquí, SOLO para los robots de vista previa y SOLO en las rutas públicas de catálogo
 * (/c, /c/<slug>, /catalogo/<sección>), se entrega una página mínima con el título y
 * la imagen del catálogo. Las personas (también el navegador interno de Instagram y de
 * Facebook) siguen exactamente como antes: la app normal, sin pasar por nada de esto.
 *
 * El nombre de la empresa: /api/textos-del-negocio pide sesión, así que sale de la
 * variable EMPRESA_NOMBRE_PUBLICO de Vercel y, si no está, del de fábrica (el mismo
 * que FABRICA.empresa.nombre_completo en utils/textosNegocio.js).
 *
 * Si la API no responde a tiempo (Render dormido), la tarjeta sale con un título
 * genérico de la empresa: nunca se deja al robot esperando ni sin respuesta.
 */
import { next } from '@vercel/functions'

export const config = {
  matcher: ['/c', '/c/:path*', '/catalogo/:path*'],
}

const API = 'https://decasa-api-b91v.onrender.com/api'
const EMPRESA_DE_FABRICA = 'Decasa Muebles y Decoración'
const ESPERA_API_MS = 3500

// Robots que arman vistas previas de enlaces. OJO: "Instagram" y "FBAN/FBAV" NO van:
// son los navegadores internos de Instagram y Facebook, es decir, personas.
const ROBOT_DE_VISTA_PREVIA = /facebookexternalhit|facebookcatalog|meta-externalagent|meta-externalfetcher|Facebot|WhatsApp|TelegramBot|Twitterbot|Slackbot|LinkedInBot|Discordbot|Pinterest|SkypeUriPreview|redditbot|Applebot|Googlebot|bingbot|Embedly|iframely|vkShare|Viber|Snapchat/i

export function esRobotDeVistaPrevia(userAgent) {
  const ua = String(userAgent ?? '')
  if (!ua) return false
  if (/\bInstagram\b|FBAN\/|FBAV\//.test(ua)) return false
  return ROBOT_DE_VISTA_PREVIA.test(ua)
}

function escapar(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]))
}

async function pedirJson(ruta, fetchImpl) {
  const control = new AbortController()
  const reloj = setTimeout(() => control.abort(), ESPERA_API_MS)
  try {
    const r = await fetchImpl(`${API}${ruta}`, { signal: control.signal, headers: { Accept: 'application/json' } })
    return r.ok ? await r.json() : null
  } catch {
    return null
  } finally {
    clearTimeout(reloj)
  }
}

// Qué mostrar en la tarjeta para esta dirección. Nunca precios.
export async function datosDeVistaPrevia(url, { empresa, fetchImpl = fetch } = {}) {
  const partes = url.pathname.replace(/\/+$/, '').split('/').filter(Boolean)
  const generico = {
    titulo: `Catálogos — ${empresa}`,
    descripcion: `Mira nuestros catálogos de muebles y decoración de ${empresa}.`,
    imagen: null,
  }

  if (partes[0] === 'c' && partes.length === 1) {
    const data = await pedirJson('/c', fetchImpl)
    return { ...generico, imagen: data?.catalogos?.find(c => c.portada_url)?.portada_url ?? null }
  }

  if (partes[0] === 'c' && partes[1]) {
    const data = await pedirJson(`/c/${encodeURIComponent(decodeURIComponent(partes[1]))}`, fetchImpl)
    if (!data?.nombre) return generico
    const paginas = Array.isArray(data.paginas) ? data.paginas : []
    // ?hoja=<id>: Elena manda una hoja puntual; la tarjeta muestra esa hoja.
    const hoja = url.searchParams.get('hoja')
    const pagina = (hoja && paginas.find(p => String(p.id) === hoja)) || paginas[0]
    return {
      titulo: `${data.nombre} — ${empresa}`,
      descripcion: data.descripcion || `Catálogo de ${data.nombre} de ${empresa}. Toca para verlo completo.`,
      imagen: pagina?.imagen_url ?? null,
    }
  }

  if (partes[0] === 'catalogo' && partes[1]) {
    const data = await pedirJson(`/catalogo/${encodeURIComponent(decodeURIComponent(partes[1]))}`, fetchImpl)
    if (!data?.seccion) return generico
    const productos = Array.isArray(data.productos) ? data.productos : []
    return {
      titulo: `${data.seccion} — ${empresa}`,
      descripcion: `Catálogo de ${data.seccion} de ${empresa}: fotos y medidas de ${productos.length === 1 ? '1 producto' : `${productos.length} productos`}.`,
      imagen: productos.find(p => p.foto_url)?.foto_url ?? null,
    }
  }

  return generico
}

export function paginaDeVistaPrevia(url, { titulo, descripcion, imagen }, empresa) {
  const t = escapar(titulo), d = escapar(descripcion), u = escapar(url.toString())
  return `<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>${t}</title>
<meta name="description" content="${d}">
<meta property="og:type" content="website">
<meta property="og:site_name" content="${escapar(empresa)}">
<meta property="og:title" content="${t}">
<meta property="og:description" content="${d}">
<meta property="og:url" content="${u}">
${imagen ? `<meta property="og:image" content="${escapar(imagen)}">\n<meta name="twitter:card" content="summary_large_image">\n<meta name="twitter:image" content="${escapar(imagen)}">` : '<meta name="twitter:card" content="summary">'}
<meta name="twitter:title" content="${t}">
<meta name="twitter:description" content="${d}">
</head>
<body><h1>${t}</h1><p>${d}</p><p><a href="${u}">Ver el catálogo</a></p></body>
</html>`
}

export default async function middleware(request) {
  if (!esRobotDeVistaPrevia(request.headers.get('user-agent'))) return next()
  try {
    const url = new URL(request.url)
    const empresa = (typeof process !== 'undefined' && process.env?.EMPRESA_NOMBRE_PUBLICO) || EMPRESA_DE_FABRICA
    const datos = await datosDeVistaPrevia(url, { empresa })
    return new Response(paginaDeVistaPrevia(url, datos, empresa), {
      status: 200,
      headers: {
        'Content-Type': 'text/html; charset=utf-8',
        // Los robots repiten la visita; una hora de caché alcanza y la tarjeta se
        // actualiza sola si cambia el catálogo.
        'Cache-Control': 'public, max-age=0, s-maxage=3600',
      },
    })
  } catch {
    // Cualquier sorpresa: la app normal, como antes.
    return next()
  }
}
