<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una factura de proveedor a crédito (30 o 60 días). Es gasto del mes de la
 * factura (estado de resultados) y sale de caja cuando se paga, en uno o
 * varios abonos: cada abono es un `Gasto` con `cuenta_por_pagar_id`, que
 * Finanzas cuenta solo como caja (el gasto ya contó con la factura).
 */
class CuentaPorPagar extends Model
{
    protected $table = 'cuentas_por_pagar';

    protected $fillable = [
        'proveedor_id', 'proveedor_nombre', 'orden_compra_id', 'concepto', 'numero_factura', 'categoria_gasto_id', 'tienda_id',
        'monto', 'fecha_factura', 'fecha_vencimiento', 'estado', 'comprobante_fotos', 'notas',
        'motivo_anulacion', 'registrado_por',
    ];

    protected function casts(): array
    {
        return [
            'monto'             => 'decimal:2',
            'fecha_factura'     => 'date',
            'fecha_vencimiento' => 'date',
            'comprobante_fotos' => 'array',
        ];
    }

    public function proveedor()
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function categoria()
    {
        return $this->belongsTo(CategoriaGasto::class, 'categoria_gasto_id');
    }

    public function tienda()
    {
        return $this->belongsTo(Tienda::class);
    }

    public function abonos()
    {
        return $this->hasMany(Gasto::class, 'cuenta_por_pagar_id')->where('estado', Gasto::PAGADO);
    }

    public function pagado(): float
    {
        return (float) ($this->relationLoaded('abonos') ? $this->abonos->sum('monto') : $this->abonos()->sum('monto'));
    }

    public function saldo(): float
    {
        return max(0.0, round((float) $this->monto - $this->pagado(), 2));
    }

    /** La orden de compra de donde salió esta factura (ciclo de compras, 2026-12-22). */
    public function ordenCompra()
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }

    /** Los renglones de la factura (solo las de una orden de compra los tienen). */
    public function renglones()
    {
        return $this->hasMany(FacturaProveedorItem::class, 'cuenta_por_pagar_id');
    }

    /**
     * Un abono (o el total): queda como gasto atado a la factura, que Finanzas cuenta solo como
     * caja (el gasto ya contó con la factura). Una sola puerta: Finanzas → Por pagar y la factura
     * de contado de Compras pasan por aquí. Con el saldo cubierto, la factura queda pagada.
     */
    public function registrarAbono(float $monto, string $fecha, ?string $metodo, ?array $fotos, ?int $usuarioId): Gasto
    {
        $saldo = $this->saldo();
        $gasto = Gasto::create([
            'categoria_gasto_id'  => $this->categoria_gasto_id,
            'cuenta_por_pagar_id' => $this->id,
            'tienda_id'           => $this->tienda_id,
            'proveedor_id'        => $this->proveedor_id,
            'concepto'            => 'Pago factura ' . ($this->numero_factura ?: $this->concepto),
            'monto'               => $monto,
            'estado'              => Gasto::PAGADO,
            'fecha_pago'          => $fecha,
            'cubre_desde'         => $this->fecha_factura,
            'cubre_hasta'         => $this->fecha_factura,
            'metodo_pago'         => $metodo ?? 'transferencia',
            'comprobante_fotos'   => $fotos,
            'comprobante_url'     => $fotos[0] ?? null,
            'registrado_por'      => $usuarioId,
        ]);
        if ($monto >= $saldo - 0.5) $this->update(['estado' => 'pagada']);
        $this->unsetRelation('abonos');

        return $gasto;
    }

    public function nombreProveedor(): ?string
    {
        return $this->proveedor?->nombre ?? $this->proveedor_nombre;
    }
}
