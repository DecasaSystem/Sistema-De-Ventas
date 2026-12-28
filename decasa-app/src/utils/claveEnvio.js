/**
 * Una clave por formulario que se llena. Va con el envío y, si la señal se cae
 * después de guardar y la persona toca otra vez, el servidor reconoce que es el
 * mismo y no lo guarda doble.
 */
export function nuevaClaveEnvio() {
  return globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`
}

/**
 * Las tiendas a cuya caja puede entrar el pago. Lo dice el servidor
 * (`orden.cajas_para_cobrar`: ids, o null si puede a cualquiera).
 */
export function tiendasDondeCobra(tiendas, cajas) {
  return Array.isArray(cajas) ? tiendas.filter(t => cajas.includes(Number(t.id))) : tiendas
}
