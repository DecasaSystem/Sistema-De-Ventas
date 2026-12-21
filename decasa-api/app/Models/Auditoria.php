<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un renglón de la bitácora de auditoría: quién creó, cambió o borró qué
 * registro, cuándo, desde dónde y con qué valores antes y después.
 *
 * Se escribe solo (trait `Concerns\Auditable` + `Support\RegistroAuditoria`),
 * nunca a mano, y no se edita ni se borra desde la app.
 */
class Auditoria extends Model
{
    protected $table = 'auditoria';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'cambios'    => 'array',
        'created_at' => 'datetime',
    ];
}
