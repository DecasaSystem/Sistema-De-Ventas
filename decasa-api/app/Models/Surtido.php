<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Surtido extends Model
{
    /** Por dónde se puede pasar de un estado a otro: ver EstadosSurtido. */
    protected static function booted(): void
    {
        static::updating(fn (Surtido $m) => \App\Support\EstadosSurtido::vigilar($m));
    }

    protected $table = 'surtidos';

    protected $fillable = ['supervisor_id', 'notas', 'estado', 'programado_para', 'fuente_fabrica', 'cancelado_at', 'cancelado_por_id', 'motivo_cancelacion'];

    protected $casts = ['programado_para' => 'datetime', 'fuente_fabrica' => 'boolean', 'cancelado_at' => 'datetime'];

    public function supervisor()
    {
        return $this->belongsTo(Usuario::class, 'supervisor_id');
    }

    public function tiendas()
    {
        return $this->hasMany(SurtidoTienda::class, 'surtido_id');
    }
}
