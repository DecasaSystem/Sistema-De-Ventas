<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** La invitación a entrar con el correo de verdad. Reglas en App\Services\InvitarCuenta. */
class InvitacionCuenta extends Model
{
    protected $table = 'invitaciones_cuenta';
    protected $fillable = ['usuario_id', 'correo', 'huella', 'invitado_por_id', 'vence_at', 'aceptada_at'];
    protected $hidden = ['huella'];
    protected $casts = ['vence_at' => 'datetime', 'aceptada_at' => 'datetime'];

    public function usuario()
    {
        return $this->belongsTo(Usuario::class);
    }
}
