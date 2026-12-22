<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una sesión de caja: apertura con base y cierre con arqueo (usuario,
 * 2026-12-22). Ver CajaCierreController para cómo se calcula lo esperado.
 */
class CajaCierre extends Model
{
    protected $table = 'caja_cierres';

    protected $fillable = [
        'tienda_id', 'caja_usuario_id', 'fecha',
        'base', 'contado_anterior', 'saldo_sistema_apertura', 'abierta_por_id', 'abierta_at', 'notas_apertura',
        'saldo_sistema_cierre', 'esperado', 'contado', 'diferencia', 'cerrada_por_id', 'cerrada_at', 'notas_cierre',
    ];

    protected function casts(): array
    {
        return [
            'fecha'                  => 'date',
            'base'                   => 'decimal:2',
            'contado_anterior'       => 'decimal:2',
            'saldo_sistema_apertura' => 'decimal:2',
            'saldo_sistema_cierre'   => 'decimal:2',
            'esperado'               => 'decimal:2',
            'contado'                => 'decimal:2',
            'diferencia'             => 'decimal:2',
            'abierta_at'             => 'datetime',
            'cerrada_at'             => 'datetime',
        ];
    }

    public function tienda()      { return $this->belongsTo(Tienda::class); }
    public function abiertaPor()  { return $this->belongsTo(Usuario::class, 'abierta_por_id'); }
    public function cerradaPor()  { return $this->belongsTo(Usuario::class, 'cerrada_por_id'); }

    /** Las sesiones de una caja: la de una tienda o la propia de alguien. */
    public function scopeDeLaCaja($q, ?int $tiendaId, ?int $usuarioId)
    {
        return $usuarioId
            ? $q->where('caja_usuario_id', $usuarioId)
            : $q->where('tienda_id', $tiendaId)->whereNull('caja_usuario_id');
    }
}
