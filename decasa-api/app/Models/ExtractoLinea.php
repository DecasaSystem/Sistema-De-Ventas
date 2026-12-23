<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una entrada de plata de un extracto, cruzada (o no) con un pago. */
class ExtractoLinea extends Model
{
    protected $table = 'extracto_lineas';

    protected $fillable = ['extracto_id', 'cuenta_bancaria_id', 'fecha', 'descripcion', 'referencia', 'valor', 'estado',
                           'pago_id', 'automatica', 'nota', 'conciliada_por_id', 'conciliada_at', 'huella'];

    protected function casts(): array
    {
        return [
            'fecha'         => 'date',
            'valor'         => 'decimal:2',
            'automatica'    => 'boolean',
            'conciliada_at' => 'datetime',
        ];
    }

    public function pago()         { return $this->belongsTo(Pago::class); }
    public function cuenta()       { return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id'); }
    public function conciliadaPor(){ return $this->belongsTo(Usuario::class, 'conciliada_por_id'); }
}
