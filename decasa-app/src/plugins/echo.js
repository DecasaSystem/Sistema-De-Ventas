import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import api from '@/api'

const key = import.meta.env.VITE_REVERB_APP_KEY

if (!key) {
  console.warn('[Echo] VITE_REVERB_APP_KEY no definida — tiempo real desactivado (polling activo).')
} else {
  window.Pusher = Pusher

  window.Echo = new Echo({
    broadcaster:       'reverb',
    key,
    wsHost:            import.meta.env.VITE_REVERB_HOST,
    wsPort:            Number(import.meta.env.VITE_REVERB_PORT) || 80,
    wssPort:           Number(import.meta.env.VITE_REVERB_PORT) || 443,
    forceTLS:          (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
    // Los canales con datos son privados (ver routes/channels.php en la API):
    // antes de suscribirse, Reverb pide permiso al backend. Se pregunta con
    // el cliente de siempre para que vaya con el token de la sesión ACTUAL
    // (cambia al alternar de perfil) y sin encender la barra de carga.
    authorizer: (channel) => ({
      authorize: (socketId, callback) => {
        api.post('/broadcasting/auth',
          { socket_id: socketId, channel_name: channel.name },
          { silencioso: true })
          .then(res => callback(null, res.data))
          .catch(err => callback(err))
      },
    }),
  })
}
