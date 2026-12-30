<?php

use App\Models\InventarioVariante;
use App\Models\InventarioVarianteConfig;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\ProductoVarianteConfig;
use App\Models\TipoVariante;
use App\Models\TipoVarianteOpcion;
use App\Support\Esquema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Una sola variante de medidas para las camas y otra para los colchones (usuario, 2026-12-30).
 *
 * Cada cama tenía su propio tipo ("Cama Miami medidas", "Cama macana medidas"…) con las mismas
 * medidas escritas distinto ("1.40", "1,40", "140", "1.40x1.90"). "Como a cada una se le puede
 * poner su propio precio por su medida, no veo la necesidad de hacer todos esos". Ahora todas
 * usan "Medidas camas" y "Medidas colchones", con las cinco medidas establecidas.
 *
 *  - Cada producto conserva SOLO las medidas que ya tenía, con su mismo precio. Las que le falten
 *    se le agregan en Inventario → Gestionar ("Agregar a este producto").
 *  - La versión es la misma fila de `producto_variante_configs`: solo cambia a qué tipo y opción
 *    apunta, así que precio, stock, telas, recetas, promociones y órdenes siguen con ella.
 *  - Los colchones Sophia, Montecarlo y Atenas llevaban la medida en la tabla de las telas
 *    (`producto_variantes.medida`): pasan al mismo sitio que los demás, con su precio y su stock.
 *  - Lo que no es una de las cinco no se fuerza: "baul 1.40" de la Bethel queda como opción aparte
 *    y el 1.00 x 1.80 del Sophia también (tiene una orden por entregar).
 *  - Un producto que no se entienda completo se deja como estaba (dos tipos de medida en el mismo
 *    producto sumarían sus precios en Nueva orden) y queda en el log.
 */
return new class extends Migration
{
    private const MEDIDAS = [
        '1.00' => '1.00 x 1.90',
        '1.20' => '1.20 x 1.90',
        '1.40' => '1.40 x 1.90',
        '1.60' => '1.60 x 1.90',
        '2.00' => '2.00 x 2.00',
    ];

    /** Nombre del tipo => categorías de producto que lo usan. */
    private const TIPOS = [
        'Medidas camas'     => ['camas'],
        'Medidas colchones' => ['colchones', 'Protector de colchón'],
    ];

    /** Opciones ya buscadas: "tipo|nombre" => opción. */
    private array $opciones = [];

    /** Tipos que dejaron de usarse en algún producto. */
    private array $tiposDejados = [];

    public function up(): void
    {
        foreach (['productos', 'tipos_variante', 'tipo_variante_opciones', 'producto_variante_configs', 'inventario_variante_configs'] as $t) {
            if (! Esquema::tabla($t)) return;
        }

        DB::transaction(function () {
            foreach (self::TIPOS as $nombre => $categorias) {
                $productos = Producto::whereIn('categoria', $categorias)->orderBy('id')->get();
                // Una empresa que no vende esto no necesita la variante.
                if ($productos->isEmpty()) continue;

                $tipo = $this->prepararTipo($nombre);
                // Todo de una: cada consulta a la base de producción es un viaje, y mientras
                // dura la transacción nadie más puede mover ese stock.
                $ids     = $productos->pluck('id');
                $configs = ProductoVarianteConfig::whereIn('producto_id', $ids)->with('opcion')->orderBy('id')->get()->groupBy('producto_id');
                $tallas  = Esquema::tabla('producto_variantes')
                    ? ProductoVariante::whereIn('producto_id', $ids)->where('activo', true)->orderBy('id')->get()->groupBy('producto_id')
                    : collect();

                foreach ($productos as $p) {
                    if ($configs->has($p->id)) $this->pasarOpciones($p, $tipo, $configs[$p->id]);
                    if ($tallas->has($p->id)) $this->pasarTallas($p, $tipo, $tallas[$p->id], $configs->has($p->id));
                }
            }
            // Los tipos viejos que quedaron sin nadie dejan de ofrecerse.
            if ($this->tiposDejados) {
                $enUso = ProductoVarianteConfig::whereIn('tipo_variante_id', $this->tiposDejados)->pluck('tipo_variante_id');
                TipoVariante::whereIn('id', array_diff($this->tiposDejados, $enUso->all()))->update(['activo' => false]);
            }
        });
    }

    /** El tipo con sus cinco medidas (reusa "Medidas camas", que ya estaba creado sin usar). */
    private function prepararTipo(string $nombre): TipoVariante
    {
        $tipo = TipoVariante::firstOrCreate(['nombre' => $nombre], ['afecta_precio' => true, 'activo' => true]);
        $tipo->update(['afecta_precio' => true, 'activo' => true]);

        foreach (TipoVarianteOpcion::where('tipo_variante_id', $tipo->id)->get() as $op) {
            $estandar = $this->medida($op->nombre);
            if ($estandar === $op->nombre) continue;

            $ocupado = $estandar && TipoVarianteOpcion::where('tipo_variante_id', $tipo->id)->where('nombre', $estandar)->exists();
            if (in_array($estandar, self::MEDIDAS, true) && ! $ocupado) {
                $op->update(['nombre' => $estandar]);
            } elseif (! ProductoVarianteConfig::where('opcion_id', $op->id)->exists()) {
                // "1.80": no es una medida establecida y nadie la usa. Deja de ofrecerse.
                $op->update(['activo' => false]);
            }
        }
        foreach (self::MEDIDAS as $medida) $this->opcion($tipo, $medida);

        return $tipo;
    }

    private function opcion(TipoVariante $tipo, string $nombre): TipoVarianteOpcion
    {
        return $this->opciones["{$tipo->id}|{$nombre}"] ??= $this->buscarOpcion($tipo, $nombre);
    }

    private function buscarOpcion(TipoVariante $tipo, string $nombre): TipoVarianteOpcion
    {
        $op = TipoVarianteOpcion::firstOrCreate(['tipo_variante_id' => $tipo->id, 'nombre' => $nombre], ['activo' => true]);
        if (! $op->activo) $op->update(['activo' => true]);

        return $op;
    }

    /** "Cama Miami medidas: 1.40" → "Medidas camas: 1.40 x 1.90", en la misma fila. */
    private function pasarOpciones(Producto $p, TipoVariante $destino, $configs): void
    {
        $yaTiene = $configs->contains('tipo_variante_id', $destino->id);

        foreach ($configs->where('tipo_variante_id', '!=', $destino->id)->groupBy('tipo_variante_id') as $tipoViejo => $filas) {
            $nombres = $filas->mapWithKeys(fn ($c) => [$c->id => $this->medida($c->opcion?->nombre)]);
            // Un tipo que no es de medidas (tela, color, baúl sí/no) no es cosa de esta migración.
            if ($nombres->filter()->isEmpty()) continue;

            if ($yaTiene || $nombres->contains(null) || $nombres->unique()->count() !== $nombres->count()) {
                Log::warning("[medidas] {$p->nombre}: sus medidas no se pasaron, revisarlas en Gestionar", [
                    'producto_id' => $p->id, 'opciones' => $filas->map(fn ($c) => $c->opcion?->nombre)->all(),
                ]);
                continue;
            }

            foreach ($filas as $c) {
                $c->update(['tipo_variante_id' => $destino->id, 'opcion_id' => $this->opcion($destino, $nombres[$c->id])->id]);
            }
            $yaTiene = true;
            $this->tiposDejados[] = $tipoViejo;
        }
    }

    /** Colchones con la medida en la tabla de las telas: pasan a opciones con su precio y su stock. */
    private function pasarTallas(Producto $p, TipoVariante $destino, $tallas, bool $yaTieneOpciones): void
    {
        $nombres = $tallas->mapWithKeys(fn ($v) => [$v->id => $this->medida($v->medida)]);
        $conTela = $tallas->contains(fn ($v) => $v->marca || $v->marca_tela || $v->nombre_color);
        // La Cama Sienna tiene telas de verdad (sin medida): esas se quedan donde están.
        if ($nombres->filter()->isEmpty()) return;

        $motivo = match (true) {
            $conTela                                             => 'mezcla tela y medida',
            $nombres->contains(null)                             => 'hay una medida que no se entiende',
            $nombres->unique()->count() !== $nombres->count()    => 'hay medidas repetidas',
            $yaTieneOpciones                                     => 'ya tiene opciones',
            $this->enCamino($tallas->pluck('id')->all())         => 'hay un surtido o traslado sin recibir',
            default                                              => null,
        };
        if ($motivo) {
            Log::warning("[medidas] {$p->nombre}: sus tallas no se pasaron ({$motivo})", ['producto_id' => $p->id]);
            return;
        }

        $tiendas = Esquema::tabla('inventario')
            ? DB::table('inventario')->where('producto_id', $p->id)->pluck('tienda_id') : collect();

        foreach ($tallas as $v) {
            $config = ProductoVarianteConfig::create([
                'producto_id'      => $p->id,
                'tipo_variante_id' => $destino->id,
                'opcion_id'        => $this->opcion($destino, $nombres[$v->id])->id,
                'precio_adicional' => $v->precio_variante ?? 0,
            ]);

            // El stock de la talla pasa entero. Lo apartado no se copia: el de una medida se
            // cuenta de las órdenes abiertas (App\Support\StockMedida), que se enlazan abajo.
            $stock = InventarioVariante::where('variante_id', $v->id)->lockForUpdate()->get()->keyBy('tienda_id');
            $vacias = [];
            foreach ($tiendas->merge($stock->keys())->unique() as $tiendaId) {
                $fila = ['config_id' => $config->id, 'tienda_id' => $tiendaId, 'cantidad_reservada' => 0,
                         'cantidad_disponible' => (int) ($stock[$tiendaId]->cantidad_disponible ?? 0)];
                // Con unidades, por el modelo (queda en el kardex); en cero, todas de una.
                if ($fila['cantidad_disponible']) InventarioVarianteConfig::create($fila);
                else $vacias[] = $fila + ['created_at' => now(), 'updated_at' => now()];
            }
            if ($vacias) InventarioVarianteConfig::insert($vacias);
            foreach ($stock as $fila) {
                $fila->cantidad_disponible = 0;
                $fila->cantidad_reservada  = 0;
                if ($fila->isDirty()) $fila->save();
            }

            // Las órdenes (también las entregadas: una garantía o devolución tiene que saber de qué
            // medida era). El texto con que se vendió no cambia; si no tenía, se le pone.
            if (Esquema::columna('orden_items', 'variante_detalle')) {
                DB::table('orden_items')->where('variante_id', $v->id)->whereNull('variante_detalle')
                    ->update(['variante_detalle' => $v->medida]);
            }
            foreach ([['orden_items', 'combo_config_id'], ['produccion', 'combo_config_id'],
                      ['promociones', 'config_id'], ['promocion_productos', 'config_id']] as [$tabla, $columna]) {
                if (! Esquema::columna($tabla, 'variante_id') || ! Esquema::columna($tabla, $columna)) continue;
                DB::table($tabla)->where('variante_id', $v->id)->whereNull($columna)
                    ->update(['variante_id' => null, $columna => $config->id]);
            }

            $v->update(['activo' => false]);
        }

        // Ya no lleva "Variantes por medida" (la forma vieja): sus medidas están en las opciones.
        if (Esquema::columna('productos', 'tiene_tallas')) {
            DB::table('productos')->where('id', $p->id)->update(['tiene_tallas' => false]);
        }
    }

    /** ¿Alguna de estas tallas va en un surtido o traslado que todavía no recibe la tienda? */
    private function enCamino(array $varianteIds): bool
    {
        $surtidos = Esquema::columna('surtido_items', 'variante_id') && DB::table('surtido_items as i')
            ->join('surtido_tiendas as st', 'st.id', '=', 'i.surtido_tienda_id')
            ->whereIn('i.variante_id', $varianteIds)->whereNotIn('st.estado', ['aceptado', 'rechazado', 'cancelado'])->exists();

        return $surtidos || (Esquema::columna('traslado_items', 'variante_id') && DB::table('traslado_items as i')
            ->join('traslados as t', 't.id', '=', 'i.traslado_id')
            ->whereIn('i.variante_id', $varianteIds)->whereNotIn('t.estado', ['completado', 'rechazado', 'cancelado'])->exists());
    }

    /**
     * El nombre unificado de una medida, o null si el texto no es una medida.
     * "1,40", "140", "1.40x1.90" y "140 x 190" → "1.40 x 1.90". "baul 1.40" → "1.40 x 1.90 con baúl".
     * Un largo distinto se respeta ("1.00 x 1.80").
     */
    private function medida(?string $texto): ?string
    {
        $t = mb_strtolower(trim((string) $texto));
        $baul = (bool) preg_match('/\bba[uú]l\b/u', $t);
        $t = trim(preg_replace('/\b(con\s+)?ba[uú]l\b/u', '', $t));

        if (! preg_match('/^(\d{1,3}(?:[.,]\d{1,2})?)\s*(?:mts?|m)?(?:\s*x\s*(\d{1,3}(?:[.,]\d{1,2})?)\s*(?:mts?|m)?)?$/u', $t, $m)) return null;

        $metros = function (string $n): string {
            $v = (float) str_replace(',', '.', $n);
            return number_format($v >= 10 ? $v / 100 : $v, 2, '.', '');
        };
        $ancho    = $metros($m[1]);
        $largo    = isset($m[2]) ? $metros($m[2]) : null;
        $estandar = self::MEDIDAS[$ancho] ?? null;

        if ($largo === null) {
            if (! $estandar) return null;
            $nombre = $estandar;
        } else {
            $nombre = "{$ancho} x {$largo}";
        }

        return $nombre . ($baul ? ' con baúl' : '');
    }

    public function down(): void
    {
        // Hacia adelante solamente: los tipos viejos quedan apagados, no borrados.
    }
};
