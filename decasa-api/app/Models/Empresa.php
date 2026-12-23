<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una empresa que usa SODEGE (usuario, 2026-12-23, Fase 5).
 *
 * SODEGE es el programa; Decasa es la empresa 1. El camino es que varias
 * empresas usen la misma instalación y la misma base, cada dato con su
 * `empresa_id` (por ahora solo `usuarios` y `tiendas`). Lo que era de Decasa y
 * estaba escrito en el código (nombre, a qué se dedica, logo) vive aquí.
 *
 * Para saber cuál es la de quien está usando el sistema: `EmpresaActual`.
 */
class Empresa extends Model
{
    protected $table = 'empresas';

    protected $fillable = ['nombre', 'nombre_completo', 'slug', 'descripcion', 'logo', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }
}
