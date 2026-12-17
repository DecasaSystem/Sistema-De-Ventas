import { comprimirImagen, nombreParaSubir } from '@/utils/comprimirImagen'

/** Sube un archivo y devuelve su URL, o null si falló. */
export async function subirFoto(file, carpeta) {
  const token = localStorage.getItem('token')
  const fd = new FormData()
  fd.append('foto', await comprimirImagen(file), nombreParaSubir(file, 'foto'))
  fd.append('folder', carpeta)
  const res  = await fetch('/api/upload/foto', {
    method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd,
  })
  const data = await res.json()
  return data.url ?? null
}
