<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un día que no se abre como siempre: el 24 y el 31 de diciembre, un
 * inventario, un cierre por obra. `tienda_id` null = todas las sedes.
 * Cerrado, o abierto de `abre` a `cierra` ("HH:MM", hora de Colombia).
 *
 * Los festivos de Colombia no se cargan aquí: los agentes los calculan solos.
 * Ver `App\Support\SedesYHorario` y `docs/contrato-agentes.md`.
 */
class DiaEspecial extends Model
{
    protected $table = 'dias_especiales';

    protected $fillable = ['fecha', 'tienda_id', 'cerrado', 'abre', 'cierra', 'nota'];

    protected function casts(): array
    {
        return [
            'fecha'     => 'date:Y-m-d',
            'tienda_id' => 'integer',
            'cerrado'   => 'boolean',
        ];
    }

    public function tienda()
    {
        return $this->belongsTo(Tienda::class);
    }
}
