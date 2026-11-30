<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Visita o tarea que alguien le asigna a otra persona (Citas → Visitas).
 * Ej.: un vendedor le asigna a quien cotiza restauraciones "ir donde la señora
 * Rosa a ver el comedor". La persona la marca realizada o no realizada y dice
 * qué pasó. Ver la migración 2026_11_30_000001_crear_visitas.
 */
class Visita extends Model
{
    protected $table = 'visitas';

    public const ESTADOS_CERRADOS = ['realizada', 'no_realizada', 'cancelada'];

    protected $fillable = [
        'tipo', 'titulo', 'detalle', 'asignado_a_id', 'asignado_por_id', 'tienda_id',
        'nombre_cliente', 'telefono', 'direccion', 'fecha', 'hora', 'orden_id',
        'estado', 'resultado', 'cerrada_at', 'cerrada_por_id',
    ];

    protected $casts = [
        'fecha'      => 'date:Y-m-d',
        'cerrada_at' => 'datetime',
    ];

    public function asignadoA()   { return $this->belongsTo(Usuario::class, 'asignado_a_id'); }
    public function asignadoPor() { return $this->belongsTo(Usuario::class, 'asignado_por_id'); }
    public function cerradaPor()  { return $this->belongsTo(Usuario::class, 'cerrada_por_id'); }
    public function tienda()      { return $this->belongsTo(Tienda::class, 'tienda_id'); }
    public function orden()       { return $this->belongsTo(Orden::class, 'orden_id'); }

    public function estaPendiente(): bool
    {
        return $this->estado === 'pendiente';
    }

    /** La puede ver: a quien se la asignaron, quien la asignó y los supervisores. */
    public function laPuedeVer(Usuario $u): bool
    {
        return $u->rol === 'supervisor'
            || (int) $this->asignado_a_id === (int) $u->id
            || (int) $this->asignado_por_id === (int) $u->id;
    }

    /** Realizada / no realizada: la marca quien la tiene que hacer (o un supervisor). */
    public function laPuedeCerrar(Usuario $u): bool
    {
        return $u->rol === 'supervisor' || (int) $this->asignado_a_id === (int) $u->id;
    }

    /** Cancelar: quien la asignó (o un supervisor). */
    public function laPuedeCancelar(Usuario $u): bool
    {
        return $u->rol === 'supervisor' || (int) $this->asignado_por_id === (int) $u->id;
    }
}
