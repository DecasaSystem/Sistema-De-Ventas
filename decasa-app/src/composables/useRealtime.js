import { onBeforeUnmount } from 'vue'

/**
 * Composable para suscribirse a canales de Reverb.
 * Limpia las suscripciones automáticamente al desmontar el componente.
 *
 * Los canales son privados: Reverb pide permiso a /api/broadcasting/auth con
 * la sesión (ver plugins/echo.js y routes/channels.php en la API). Antes eran
 * públicos y los escuchaba cualquiera con la llave de Reverb, sin cuenta.
 *
 * Uso:
 *   const { listen } = useRealtime()
 *   listen('ordenes', 'orden.actualizada', (data) => { ... })
 */
export function useRealtime() {
  const subs = [] // [{ channel, eventName }]

  function listen(channelName, eventName, callback) {
    if (!window.Echo) return
    window.Echo.private(channelName).listen('.' + eventName, callback)
    subs.push({ channelName, eventName })
  }

  onBeforeUnmount(() => {
    const canalesVistos = new Set()
    subs.forEach(({ channelName, eventName }) => {
      window.Echo?.private(channelName).stopListening('.' + eventName)
      canalesVistos.add(channelName)
    })
    canalesVistos.forEach(ch => window.Echo?.leave(ch))
  })

  return { listen }
}
