import api from '@/api'

// Bitácora de auditoría (Gestión → Auditoría): quién cambió qué, antes y después.
export const getAuditoria = (params = {}) => api.get('/auditoria', { params })
