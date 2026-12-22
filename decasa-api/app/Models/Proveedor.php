<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Proveedor extends Model
{
    // Sin esto Eloquent pluraliza en inglés y busca "proveedors".
    protected $table = 'proveedores';

    protected $fillable = [
        'nombre', 'contacto', 'telefono', 'usuario_whatsapp', 'correo',
        'productos', 'direccion', 'notas', 'activo', 'dias_credito',
    ];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
