<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un extracto subido (de un banco, de Bold…). */
class ExtractoBancario extends Model
{
    protected $table = 'extractos_bancarios';

    protected $fillable = ['cuenta_bancaria_id', 'archivo', 'desde', 'hasta', 'lineas', 'repetidas', 'subido_por_id'];

    protected function casts(): array
    {
        return ['desde' => 'date', 'hasta' => 'date'];
    }

    public function cuenta()    { return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id'); }
    public function subidoPor() { return $this->belongsTo(Usuario::class, 'subido_por_id'); }
}
