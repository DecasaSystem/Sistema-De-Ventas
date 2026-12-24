<?php

namespace App\Models;

use App\Models\Concerns\DeLaEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Un apartado de la Reserva: una sala, la parte de atrás, otro almacén… El
 * nombre lo pone la empresa. Ver App\Services\SeccionesReserva.
 */
class ReservaSeccion extends Model
{
    use DeLaEmpresa;

    protected $table = 'reserva_secciones';

    protected $fillable = ['nombre', 'creado_por'];
}
