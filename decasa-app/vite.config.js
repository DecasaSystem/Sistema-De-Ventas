import { fileURLToPath, URL } from 'node:url'
import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

// Cada compilación lleva su versión: va dentro del código (__VERSION_APP__) y en
// /version.json. La app abierta compara las dos y, si no son iguales, avisa que
// hay una versión nueva (components/common/AvisoVersionNueva.vue). Sin esto,
// quien tenía la app abierta desde antes de subir algo seguía con lo viejo sin
// saberlo (2026-10-29: el Excel de Listas le bajaba el de octubre).
const VERSION_APP = process.env.VERCEL_GIT_COMMIT_SHA?.slice(0, 12) || String(Date.now())

const versionJson = {
  name: 'version-app',
  apply: 'build',
  generateBundle() {
    this.emitFile({ type: 'asset', fileName: 'version.json', source: JSON.stringify({ version: VERSION_APP }) })
  },
}

// La política de contenido (qué puede cargar la app, vercel.json) tiene dos cosas
// que se dañan calladas al cambiar otra: la huella del script corto de index.html
// y la dirección del servidor (tiempo real y logo). Se revisa al compilar: mejor
// que no compile a que la app publicada quede sin tiempo real.
const revisarPolitica = {
  name: 'revisar-politica',
  apply: 'build',
  transformIndexHtml: {
    order: 'post',
    handler(html) {
      const { headers, rewrites } = JSON.parse(readFileSync(new URL('./vercel.json', import.meta.url), 'utf8'))
      const politica = headers.flatMap(h => h.headers).find(h => h.key.startsWith('Content-Security-Policy'))?.value ?? ''
      for (const [, guion] of html.matchAll(/<script>([\s\S]*?)<\/script>/g)) {
        // El navegador saca la huella con saltos de línea de Linux.
        const huella = `'sha256-${createHash('sha256').update(guion.replace(/\r\n/g, '\n')).digest('base64')}'`
        if (!politica.includes(huella)) throw new Error(`Cambió el script de index.html: pon ${huella} en script-src de vercel.json.`)
      }
      const servidor = new URL(rewrites.find(r => r.source.startsWith('/api/')).destination).host
      for (const host of [servidor, process.env.VITE_REVERB_HOST].filter(Boolean)) {
        if (!politica.includes(`wss://${host}`)) throw new Error(`El servidor ${host} no está en connect-src e img-src de vercel.json (https:// y wss://).`)
      }
    },
  },
}

export default defineConfig({
  plugins: [vue(), tailwindcss(), versionJson, revisarPolitica],
  define: {
    __VERSION_APP__: JSON.stringify(VERSION_APP),
  },
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  server: {
    proxy: {
      '/api': {
        target: 'http://decasa-api.test',
        changeOrigin: true,
      },
      '/storage': {
        target: 'http://decasa-api.test',
        changeOrigin: true,
      },
    },
  },
})
