<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * De dónde puede ser un archivo que se guarda por su enlace: fotos, firmas,
 * anexos, bocetos, comprobantes, soportes (auditoría de seguridad, S12).
 *
 * La app sube el archivo a Cloudinary y después manda el enlace. El servidor lo
 * guardaba sin mirar, así que por la API se podía dejar como "comprobante" una
 * página falsa que un supervisor abre, o una foto en un sitio propio que se
 * cambia después de aprobada. Ahora solo entra lo que está en NUESTRA cuenta.
 *
 * Lo revisa App\Http\Middleware\SoloArchivosNuestros en todo lo que se guarda.
 */
class UrlDeArchivo
{
    /**
     * Dónde hay enlaces guardados de antes. Un enlace de otro sitio que ya está
     * aquí se deja pasar: las pantallas de editar vuelven a mandar las fotos que
     * ya tenía el registro, y una orden vieja no puede quedar sin poderse
     * guardar. No hace falta sumar tablas nuevas: en esas no hay nada de antes.
     */
    private const DONDE = [
        'anexos_garantia' => ['firma_url'],
        'caja_movimientos' => ['comprobante_url'],
        'catalogo_paginas' => ['imagen_url'],
        'catalogo_telas' => ['foto_url'],
        'catalogos' => ['portada_url'],
        'compras' => ['factura_foto_url'],
        'devoluciones' => ['foto_url'],
        'encargos' => ['foto_url'],
        'fichas_tecnicas' => ['foto_url'],
        'gastos' => ['comprobante_url'],
        'modulo_items' => ['foto_url'],
        'orden_items' => ['boceto_url'],
        'orden_mensajes' => ['imagen_url'],
        'ordenes' => ['anexo_foto_url', 'declaracion_foto_url', 'factura_foto_url', 'firma_url'],
        'pagos' => ['comprobante_url'],
        'prefabricados' => ['foto_url'],
        'produccion_retornos' => ['foto_url'],
        'producto_variantes' => ['foto_url'],
        'productos' => ['foto_url', 'foto_url_2'],
        'usuarios' => ['firma_url'],
    ];

    /** Las que guardan varias, como lista JSON. */
    private const LISTAS = [
        'cuentas_por_pagar' => ['comprobante_fotos'],
        'garantias' => ['fotos', 'visita_fotos'],
        'gastos' => ['comprobante_fotos'],
        'orden_items' => ['boceto_fotos'],
        'orden_mensajes' => ['imagenes'],
        'ordenes' => ['factura_fotos'],
        'pagos' => ['comprobante_fotos'],
        'recepciones_compra' => ['fotos'],
        'solicitudes_cambio' => ['soportes'],
    ];

    /**
     * ¿Está en nuestra cuenta de Cloudinary, subido (no traído de otro lado)?
     *
     * Se compara el enlace entero y no solo el dominio que saca parse_url:
     * `https://otro.com\@res.cloudinary.com/…` para PHP es de Cloudinary y para
     * el navegador es de otro.com. Y `/image/fetch/https://…` está en Cloudinary
     * pero muestra lo que haya en otro sitio.
     */
    public static function esNuestro(string $url): bool
    {
        $nube = (string) config('services.cloudinary.cloud_name');
        // Sin cuenta configurada (local, pruebas) o apagado a propósito: al
        // menos que sea https y no un javascript: o un data:.
        if ($nube === '' || ! config('services.cloudinary.solo_nuestra', true)) return self::noEsPeligroso($url);

        return self::limpio($url)
            && preg_match('#^https://res\.cloudinary\.com/' . preg_quote($nube, '#') . '/(image|video|raw)/upload/.#D', $url) === 1;
    }

    /** Un enlace https de otro sitio, o algo que ni siquiera es un enlace. */
    public static function noEsPeligroso(string $url): bool
    {
        if (preg_match('#^https://[^/@\s]+(/|$)#iD', $url) && self::limpio($url)) return true;

        // Sin esquema ni dominio ("foto.jpg", "/storage/x.jpg"): no sale de aquí.
        return ! preg_match('#^\s*([a-z][a-z0-9+.\-]*:|[/\\\\]{2})#i', $url) && self::limpio($url);
    }

    /**
     * ¿Todos estos ya estaban guardados en algún registro?
     *
     * @param string[] $urls
     */
    public static function yaEstaban(array $urls): bool
    {
        foreach (array_unique($urls) as $url) {
            if (! self::noEsPeligroso($url) || ! self::yaEstaba($url)) return false;
        }

        return true;
    }

    /** Una sola consulta: cada viaje a la base cuesta, y esto casi nunca pasa. */
    private static function yaEstaba(string $url): bool
    {
        $partes = $valores = [];
        foreach (self::DONDE as $tabla => $columnas) {
            foreach ($columnas as $c) {
                if (! Esquema::tabla($tabla) || ! Esquema::columna($tabla, $c)) continue;
                $partes[]  = "SELECT 1 AS hay FROM {$tabla} WHERE {$c} = ?";
                $valores[] = $url;
            }
        }
        // MySQL guarda las listas con "/" y otras (texto) quedan con "\/".
        $suelta  = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $escapada = json_encode($url);
        foreach (self::LISTAS as $tabla => $columnas) {
            foreach ($columnas as $c) {
                if (! Esquema::tabla($tabla) || ! Esquema::columna($tabla, $c)) continue;
                $partes[] = "SELECT 1 AS hay FROM {$tabla} WHERE INSTR(CAST({$c} AS CHAR), ?) > 0 OR INSTR(CAST({$c} AS CHAR), ?) > 0";
                array_push($valores, $suelta, $escapada);
            }
        }
        if (! $partes) return false;

        return (bool) DB::select('SELECT 1 AS hay FROM (' . implode(' UNION ALL ', $partes) . ') AS enlaces LIMIT 1', $valores);
    }

    /** Sin espacios, barras al revés, comillas ni "..", que cada navegador entiende a su manera. */
    private static function limpio(string $url): bool
    {
        return ! preg_match('#[\x00-\x20\x7f\\\\"\'<>`]#', $url)
            && ! preg_match('#(^|/)(\.|%2e){2}(/|$)#i', $url);
    }
}
