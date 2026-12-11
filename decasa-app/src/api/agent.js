import api from './index.js'

// messages: array de { role, content, image? }
// image es un data URL base64 (solo en mensajes de usuario con foto/boceto)
// pantallaActual: clave de la pantalla donde está la persona (ver
// PANTALLAS_DEL_ASISTENTE en AgentChat.vue), para que el asistente la siga guiando ahí.
export const chatWithAgent = (messages, pantallaActual = null) =>
  api.post('/agent/chat', { messages, pantalla_actual: pantallaActual })
