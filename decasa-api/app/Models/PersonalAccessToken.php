<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as TokenDeSanctum;

/**
 * El token de sesión, sin la escritura que se hacía en cada petición.
 *
 * Sanctum anota `last_used_at` CADA vez que alguien llama a la API: un UPDATE
 * a la base antes de responder, en todas las pantallas, todas las veces. Con
 * la base lejos del servidor eso eran ~200 ms por llamada (medido, ver
 * MEMORY.md §4, rendimiento), y el dato no lo lee nada del programa: la sesión
 * vence por `created_at` / `expires_at`, no por el último uso.
 *
 * Se sigue anotando, pero como mucho una vez cada MINUTOS_ENTRE_ANOTACIONES:
 * sigue diciendo si un token está vivo, que es para lo único que serviría.
 */
class PersonalAccessToken extends TokenDeSanctum
{
    public const MINUTOS_ENTRE_ANOTACIONES = 10;

    private const COLUMNAS = ['id', 'tokenable_type', 'tokenable_id', 'name', 'token', 'abilities',
        'last_used_at', 'expires_at', 'created_at', 'updated_at'];

    /**
     * El token y su dueño en una sola consulta.
     *
     * Sanctum busca el token y después el usuario: dos viajes a la base antes
     * de empezar, en todas las peticiones (2026-12-23). No se guarda nada entre
     * peticiones a propósito: desactivar a alguien tiene que cerrarle la puerta
     * de una (AppServiceProvider, authenticateAccessTokensUsing).
     */
    public static function findToken($token)
    {
        [$id, $secreto] = str_contains($token, '|') ? explode('|', $token, 2) : [null, $token];
        $hash = hash('sha256', $secreto);

        $modelo  = new static;
        $usuario = new Usuario;
        $fila = $modelo->newQuery()->toBase()
            ->from($modelo->getTable() . ' as t')
            ->leftJoin($usuario->getTable() . ' as u', fn ($j) => $j->on('u.id', '=', 't.tokenable_id')
                ->where('t.tokenable_type', $usuario->getMorphClass()))
            ->when($id !== null, fn ($q) => $q->where('t.id', $id), fn ($q) => $q->where('t.token', $hash))
            ->select('u.*')
            ->addSelect(array_map(fn ($c) => "t.$c as token__$c", self::COLUMNAS))
            ->first();
        if (! $fila || ! hash_equals((string) $fila->token__token, $hash)) return null;

        $delToken = $delUsuario = [];
        foreach ((array) $fila as $columna => $valor) {
            if (str_starts_with($columna, 'token__')) $delToken[substr($columna, 7)] = $valor;
            else $delUsuario[$columna] = $valor;
        }

        $conexion = $modelo->getConnection()->getName();
        $hallado  = $modelo->newFromBuilder($delToken, $conexion);
        if ($hallado->tokenable_type === $usuario->getMorphClass()) {
            $hallado->setRelation('tokenable', $delUsuario['id'] === null
                ? null : $usuario->newFromBuilder($delUsuario, $conexion));
        }

        return $hallado;
    }

    public function save(array $options = [])
    {
        if ($this->soloCambiaElUltimoUsoYEsReciente()) {
            // Nada que guardar: el que hay todavía sirve.
            $this->syncOriginalAttribute('last_used_at');
            return true;
        }

        return parent::save($options);
    }

    private function soloCambiaElUltimoUsoYEsReciente(): bool
    {
        if (! $this->exists || array_keys($this->getDirty()) !== ['last_used_at']) {
            return false;
        }

        $anterior = $this->getOriginal('last_used_at');

        return $anterior !== null
            && $anterior->gt(now()->subMinutes(self::MINUTOS_ENTRE_ANOTACIONES));
    }
}
