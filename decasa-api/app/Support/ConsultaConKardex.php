<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Consulta de los modelos del stock que anota en el kardex lo que cambia con
 * una consulta (`Inventario::where(...)->increment(...)`, `->update([...])`,
 * `->delete()`), que se salta los eventos del modelo.
 *
 * Lo que se hace sobre un registro ya cargado (`$inv->increment(...)`,
 * `$inv->save()`) pasa por aquí también, pero eso lo anotan los eventos del
 * modelo: aquí se deja pasar (`$model->exists`), si no quedaría dos veces.
 *
 * Costo: el caso de todos los días —sumar o restar a UNA fila nombrada por su
 * llave completa (producto + tienda…)— no hace ninguna consulta de más: la
 * llave sale del `where` y la cantidad de lo que se suma. En lo demás (un
 * `update` con el valor nuevo, un `delete`, un `where` por id o por varias
 * filas) se leen antes las filas que se van a tocar: una consulta más.
 *
 * El trabajo se hace una sola vez y nunca depende del libro: si preparar la
 * anotación falla, se anota en el log y la consulta corre igual.
 */
class ConsultaConKardex extends Builder
{
    public function increment($column, $amount = 1, array $extra = [])
    {
        return $this->conKardex('suma', [$column => $amount], fn () => parent::increment($column, $amount, $extra));
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        return $this->conKardex('suma', [$column => -$amount], fn () => parent::decrement($column, $amount, $extra));
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        return $this->conKardex('suma', $columns, fn () => parent::incrementEach($columns, $extra));
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        return $this->conKardex('suma', array_map(fn ($v) => -$v, $columns), fn () => parent::decrementEach($columns, $extra));
    }

    public function update(array $values)
    {
        return $this->conKardex('fija', $values, fn () => parent::update($values));
    }

    public function delete()
    {
        return $this->conKardex('borra', [], fn () => parent::delete());
    }

    private function conKardex(string $modo, array $valores, \Closure $hacer)
    {
        $modelo = $this->getModel();
        if ($modelo->exists || ! RegistroKardex::activo()) {
            return $hacer();
        }

        $plan = null;
        try {
            $plan = $this->planear($modo, $valores);
        } catch (\Throwable $e) {
            Log::warning('[kardex] no se pudo preparar la anotación', ['error' => $e->getMessage()]);
        }

        $resultado = $hacer();

        if ($plan) {
            try {
                $this->anotar($plan, $resultado);
            } catch (\Throwable $e) {
                Log::warning('[kardex] no se pudo anotar la consulta', ['error' => $e->getMessage()]);
            }
        }

        return $resultado;
    }

    private function planear(string $modo, array $valores): ?array
    {
        $def = $this->getModel()::kardexDefinicion();
        $campos = $def['campos'];

        $tocados = $modo === 'borra'
            ? array_keys($campos)
            : array_values(array_intersect(array_keys($campos), array_keys($valores)));
        if (! $tocados) return null;

        // Sumar a una fila nombrada por su llave completa: no hace falta leer nada.
        if ($modo === 'suma' && ($llave = $this->llaveDelWhere($def)) !== null) {
            foreach ($tocados as $c) {
                if (! is_numeric($valores[$c])) return null;
            }
            return compact('modo', 'def', 'tocados', 'valores', 'llave');
        }

        $pk = $this->getModel()->getKeyName();
        $columnas = array_values(array_unique(array_merge([$pk], array_keys($def['llave']), array_keys($campos))));
        $antes = (clone $this)->toBase()->get($columnas)->map(fn ($f) => (array) $f)->all();
        if (! $antes) return null;

        return compact('modo', 'def', 'tocados', 'valores', 'antes', 'pk');
    }

    private function anotar(array $plan, $resultado): void
    {
        $def = $plan['def'];

        if (isset($plan['llave'])) {
            if ((int) $resultado < 1) return; // no existía la fila: no se movió nada
            foreach ($plan['tocados'] as $c) {
                RegistroKardex::mover($def, $plan['llave'], $c, (float) $plan['valores'][$c], null);
            }
            return;
        }

        $despues = [];
        if ($plan['modo'] === 'fija') {
            $hayExpresion = false;
            foreach ($plan['tocados'] as $c) {
                if ($plan['valores'][$c] instanceof Expression) $hayExpresion = true;
            }
            if ($hayExpresion) {
                $ids = array_column($plan['antes'], $plan['pk']);
                $despues = $this->getModel()->newQueryWithoutScopes()->toBase()
                    ->whereIn($plan['pk'], $ids)->get(array_merge([$plan['pk']], $plan['tocados']))
                    ->keyBy($plan['pk'])->map(fn ($f) => (array) $f)->all();
            }
        }

        foreach ($plan['antes'] as $fila) {
            $llave = [];
            foreach ($def['llave'] as $columna => $destino) {
                $llave[$destino] = $fila[$columna] === null ? null : (int) $fila[$columna];
            }

            foreach ($plan['tocados'] as $c) {
                $antes = (float) ($fila[$c] ?? 0);
                switch ($plan['modo']) {
                    case 'suma':
                        $mov = (float) $plan['valores'][$c];
                        $saldo = $antes + $mov;
                        break;
                    case 'borra':
                        $mov = -$antes;
                        $saldo = 0.0;
                        break;
                    default: // fija
                        $nuevo = $plan['valores'][$c] instanceof Expression
                            ? ($despues[$fila[$plan['pk']]][$c] ?? null)
                            : $plan['valores'][$c];
                        if (! is_numeric($nuevo)) continue 2;
                        $saldo = (float) $nuevo;
                        $mov = $saldo - $antes;
                }
                RegistroKardex::mover($def, $llave, $c, $mov, $saldo);
            }
        }
    }

    /**
     * Si el `where` es solo "columna = valor" con TODAS las columnas de la
     * llave, la devuelve ya con los nombres del kardex. Si hay un `or`, un
     * `whereIn`, un join o falta una columna, null (se leen las filas).
     */
    private function llaveDelWhere(array $def): ?array
    {
        $q = $this->getQuery();
        if (! empty($q->joins) || ! empty($q->limit)) return null;

        $iguales = [];
        foreach ($q->wheres as $w) {
            if (($w['boolean'] ?? 'and') !== 'and') return null;
            if (($w['type'] ?? '') !== 'Basic' || ($w['operator'] ?? '') !== '=') continue;
            if (! is_scalar($w['value'] ?? null)) continue;
            $col = $w['column'] instanceof Expression ? null : (string) $w['column'];
            if ($col === null) continue;
            $col = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
            $iguales[$col] = $w['value'];
        }

        $llave = [];
        foreach ($def['llave'] as $columna => $destino) {
            if (! array_key_exists($columna, $iguales)) return null;
            $llave[$destino] = (int) $iguales[$columna];
        }

        return $llave;
    }
}
