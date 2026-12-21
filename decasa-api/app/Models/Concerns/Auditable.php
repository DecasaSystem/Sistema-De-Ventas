<?php

namespace App\Models\Concerns;

use App\Support\RegistroAuditoria;

/**
 * El modelo deja rastro en la bitácora de auditoría (tabla `auditoria`) cada
 * vez que se crea, cambia o borra: quién, cuándo, desde dónde, y el valor de
 * antes y de después de cada campo que cambió.
 *
 * Solo ve lo que pasa por Eloquent (`save`, `update`, `create`, `delete` de
 * un modelo). Lo que se cambia con el constructor de consultas
 * (`DB::table(...)->update`, `->increment`) no pasa por aquí: el stock, por
 * ejemplo, tendrá su propio libro (kardex, Fase 1 de la auditoría ERP).
 *
 * Un modelo puede dejar campos por fuera con `camposSinAuditar()` (contadores
 * que cambian solos, cachés, fotos en base64…).
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($m) => RegistroAuditoria::anotar($m, 'creado'));
        static::updated(fn ($m) => RegistroAuditoria::anotar($m, 'actualizado'));
        static::deleted(fn ($m) => RegistroAuditoria::anotar($m, 'eliminado'));
    }
}
