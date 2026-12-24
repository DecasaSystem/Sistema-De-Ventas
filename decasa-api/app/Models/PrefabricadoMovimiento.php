<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un renglón del historial de un prefabricado: qué entró o salió, quién y por qué. */
class PrefabricadoMovimiento extends Model
{
    protected $table = 'prefabricado_movimientos';

    const UPDATED_AT = null;

    /**
     * entrada = a mano · taller = salió de una fabricación · salida · ajuste = conteo
     * produccion = se usó al arrancar una pieza · devuelto = esa pieza se canceló
     * terminado = se pasó directo a Terminados de la Reserva (atajo)
     * pasado = era otro producto: su stock pasó al correcto (sale de uno y entra al otro)
     */
    public const TIPOS = ['entrada', 'taller', 'salida', 'ajuste', 'produccion', 'devuelto', 'terminado', 'pasado'];

    protected $fillable = [
        'prefabricado_id',
        'tipo',
        'cantidad',
        'saldo',
        'motivo',
        'produccion_id',
        'usuario_id',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'saldo'    => 'integer',
        ];
    }

    public function prefabricado()
    {
        return $this->belongsTo(Prefabricado::class, 'prefabricado_id');
    }

    public function usuario()
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function produccion()
    {
        return $this->belongsTo(Produccion::class, 'produccion_id');
    }
}
