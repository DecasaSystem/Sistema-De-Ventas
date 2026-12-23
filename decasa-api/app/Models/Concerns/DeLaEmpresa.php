<?php

namespace App\Models\Concerns;

use App\Support\EmpresaActual;
use App\Support\Esquema;

/**
 * El registro es de una empresa (`empresa_id`) — Fase 5, usuario 2026-12-23.
 *
 * Por ahora solo llena la empresa al crear: la de quien lo crea o, sin sesión,
 * la primera (hoy Decasa). Todavía NO filtra las consultas: con una sola
 * empresa no hace falta, y un filtro global puesto a medias escondería datos.
 * El filtro (scope global) va cuando todas las tablas tengan su `empresa_id`;
 * el orden está en docs/PLAN.md, Fase 5.
 *
 * Sin la columna (pruebas con su propio esquema) no hace nada.
 */
trait DeLaEmpresa
{
    public static function bootDeLaEmpresa(): void
    {
        static::creating(function ($modelo) {
            if ($modelo->getAttribute('empresa_id') !== null) return;
            if (! Esquema::columna($modelo->getTable(), 'empresa_id')) return;

            $id = EmpresaActual::id();
            if ($id !== null) $modelo->setAttribute('empresa_id', $id);
        });
    }
}
