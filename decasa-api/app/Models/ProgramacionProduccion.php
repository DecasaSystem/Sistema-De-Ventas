<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * El plan del taller para un día o una semana (usuario, 2026-12-22): qué se va
 * a fabricar, cuántos, qué día arranca cada cosa y quién hace cada paso. Cada
 * producto programado es una pieza de `produccion` (pendiente hasta su día), así
 * que el tablero, Carga de trabajo y la orden de producción la ven como a
 * cualquier otra. La regla vive en App\Services\Produccion\ProgramacionDelTaller.
 */
class ProgramacionProduccion extends Model
{
    protected $table = 'programaciones_produccion';

    protected $fillable = ['desde', 'hasta', 'nombre', 'notas', 'creado_por'];

    protected function casts(): array
    {
        return [
            'desde' => 'date',
            'hasta' => 'date',
        ];
    }

    public function piezas()
    {
        return $this->hasMany(Produccion::class, 'programacion_id');
    }

    public function creador()
    {
        return $this->belongsTo(Usuario::class, 'creado_por');
    }

    /** "Lunes 5 de enero" o "Semana del 5 al 10 de enero", si no le pusieron nombre. */
    public function titulo(): string
    {
        if ($this->nombre) return $this->nombre;

        $d = $this->desde->copy()->locale('es');
        $h = $this->hasta->copy()->locale('es');
        if ($d->isSameDay($h)) {
            return ucfirst($d->isoFormat('dddd D [de] MMMM'));
        }

        return $d->month === $h->month
            ? 'Del ' . $d->isoFormat('dddd D') . ' al ' . $h->isoFormat('dddd D [de] MMMM')
            : 'Del ' . $d->isoFormat('D [de] MMMM') . ' al ' . $h->isoFormat('D [de] MMMM');
    }
}
