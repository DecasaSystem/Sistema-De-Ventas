<?php

namespace App\Models\Concerns;

use App\Support\ConsultaConKardex;
use App\Support\RegistroKardex;

/**
 * Modelos del stock: todo cambio de saldo queda en el kardex
 * (ver `App\Support\RegistroKardex`). El modelo dice en `kardexDefinicion()`
 * su nivel, su llave (columna del modelo => columna del kardex) y sus campos
 * de saldo (columna => 'disponible' | 'reservada').
 */
trait LlevaKardex
{
    public static function bootLlevaKardex(): void
    {
        static::created(fn ($m) => RegistroKardex::delModelo($m, 'creado'));
        static::updated(fn ($m) => RegistroKardex::delModelo($m, 'actualizado'));
        static::deleted(fn ($m) => RegistroKardex::delModelo($m, 'eliminado'));
    }

    public function newEloquentBuilder($query)
    {
        return new ConsultaConKardex($query);
    }
}
