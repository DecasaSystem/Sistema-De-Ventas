<?php

namespace App\Models;

use App\Support\Esquema;
use Illuminate\Database\Eloquent\Model;

/**
 * Una cuenta que recibe plata de los clientes (banco, datáfono, billetera).
 * Conciliación bancaria, usuario 2026-12-22. Ver ConciliacionController.
 */
class CuentaBancaria extends Model
{
    protected $table = 'cuentas_bancarias';

    public const TIPOS = ['banco' => 'Banco', 'datafono' => 'Datáfono', 'billetera' => 'Billetera', 'otro' => 'Otra'];

    protected $fillable = ['nombre', 'tipo', 'ultimos_digitos', 'recibe_transferencias', 'recibe_tarjeta', 'columnas', 'activa', 'notas'];

    protected function casts(): array
    {
        return [
            'recibe_transferencias' => 'boolean',
            'recibe_tarjeta'        => 'boolean',
            'activa'                => 'boolean',
            'columnas'              => 'array',
        ];
    }

    /** ¿Qué medios de pago llegan a esta cuenta? */
    public function mediosQueRecibe(): array
    {
        $m = [];
        if ($this->recibe_transferencias) array_push($m, 'transferencia', 'otro');
        if ($this->recibe_tarjeta) array_push($m, 'tarjeta', 'addi');
        return $m;
    }

    /**
     * Las cuentas activas que reciben ese medio de pago. Con una sola, el pago
     * se le pone solo; con varias, se escoge al pagar (o lo dice la conciliación).
     */
    /** El id si esa cuenta activa recibe ese medio; si no, null (se ignora). */
    public static function valida($id, ?string $metodo): ?int
    {
        if (! $id) return null;
        return self::paraMedio($metodo)->firstWhere('id', (int) $id)?->id;
    }

    public static function paraMedio(?string $metodo)
    {
        if (! $metodo || $metodo === 'efectivo' || ! Esquema::tabla('cuentas_bancarias')) return collect();
        $col = in_array($metodo, ['tarjeta', 'addi'], true) ? 'recibe_tarjeta' : 'recibe_transferencias';
        return self::where('activa', true)->where($col, true)->orderBy('nombre')->get();
    }
}
