<?php

namespace App\Models;

use App\Support\AjustesCostos;
use App\Support\Esquema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class FichaTecnica extends Model
{
    protected $table = 'fichas_tecnicas';

    protected $fillable = [
        'nombre',
        'descripcion',          // el nombre que tenía antes de vincularla a un producto
        'categoria',
        'producto_id',
        'variante_config_id',   // la versión del producto (null = la receta del producto)
        'costo_materiales',
        'costo_mano_obra',
        'costo_total',
        'ruta_excel',
        'foto_url',
        'pct_desperdicio',      // % propio de desperdicio de materiales (null = el general de Tarifas)
        'costo_desperdicio',
        'costo_indirectos',
        'archivada_at',         // borrar = archivar: deja de ser la receta de nada, se puede devolver
        'copia_de_id',          // la receta de la que se copió (otra medida o la general)
        'copia_pct',            // con qué % se ajustaron las cantidades al copiarla
    ];

    protected function casts(): array
    {
        return [
            'costo_materiales' => 'decimal:2',
            'costo_mano_obra'  => 'decimal:2',
            'costo_total'      => 'decimal:2',
        ];
    }

    public function items()
    {
        return $this->hasMany(FichaTecnicaItem::class)->orderBy('orden');
    }

    /** Producto del catálogo que se fabrica con esta ficha (para el margen). */
    public function producto()
    {
        return $this->belongsTo(Producto::class);
    }

    /** Versión del producto (la cama de 1.40) cuya receta es esta ficha. */
    public function varianteConfig()
    {
        return $this->belongsTo(ProductoVarianteConfig::class, 'variante_config_id');
    }

    /**
     * Recalcula los totales de una ficha a partir de sus ítems. Única puerta: Materiales,
     * Tarifas, reemplazar, editar y el desperdicio general pasan por aquí.
     *
     * costo_total = materiales + desperdicio + mano de obra + indirectos (AjustesCostos; con
     * los dos en 0 % es lo de siempre). Si el total cambió, queda en el historial de la receta
     * con el porqué (`$motivo`) y quién lo hizo: así se ve "la cama Bali costaba X en agosto".
     */
    public static function recalcularTotales(int $fichaId, ?string $motivo = null): void
    {
        self::recalcularVarias([$fichaId], $motivo);
    }

    /**
     * Lo mismo para muchas recetas a la vez, en pocas consultas: cambiar el desperdicio general
     * o el valor por hora de un oficio mueve cientos de recetas, y una por una (4 consultas de
     * ~200 ms cada una contra Aiven) eran minutos y el proxy cortaba la petición.
     *
     * @param  int[]|null  $ids  null = todas
     * @return array<int, float>  ficha_id => cuánto cambió su costo total (solo las que cambiaron)
     */
    public static function recalcularVarias(?array $ids, ?string $motivo = null): array
    {
        $extras   = self::hayExtras();
        $conHist  = Esquema::tabla('ficha_costo_historial');
        $usuario  = auth()->id();
        $cambios  = [];

        $q = DB::table('fichas_tecnicas')->orderBy('id');
        if ($ids !== null) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (! $ids) return [];
        }

        $procesar = function ($fichas) use ($extras, $conHist, $usuario, $motivo, &$cambios) {
            $sumas = DB::table('ficha_tecnica_items')
                ->whereIn('ficha_tecnica_id', $fichas->pluck('id'))
                ->groupBy('ficha_tecnica_id')
                ->selectRaw('ficha_tecnica_id,
                    SUM(CASE WHEN es_mano_obra = 1 THEN 0 ELSE subtotal END) AS mat,
                    SUM(CASE WHEN es_mano_obra = 1 THEN subtotal ELSE 0 END) AS mo')
                ->get()->keyBy('ficha_tecnica_id');

            $filas = [];
            $hist  = [];
            foreach ($fichas as $f) {
                $s   = $sumas->get($f->id);
                $mat = round((float) ($s->mat ?? 0), 2);
                $mo  = round((float) ($s->mo ?? 0), 2);
                $c   = ['costo_materiales' => $mat, 'costo_mano_obra' => $mo, 'costo_total' => round($mat + $mo, 2)];
                if ($extras) {
                    $e = AjustesCostos::extras($mat, $mo, $f->pct_desperdicio !== null ? (float) $f->pct_desperdicio : null);
                    $c += ['costo_desperdicio' => $e['desperdicio'], 'costo_indirectos' => $e['indirectos']];
                    $c['costo_total'] = $e['total'];
                }

                $antes = round((float) $f->costo_total, 2);
                $igual = true;
                foreach ($c as $col => $v) {
                    if (round((float) $f->{$col}, 2) !== $v) { $igual = false; break; }
                }
                if (! $igual) $filas[$f->id] = $c;
                if ($antes !== $c['costo_total']) $cambios[$f->id] = round($c['costo_total'] - $antes, 2);

                if ($conHist && ($antes !== $c['costo_total'] || $motivo === self::MOTIVO_CREADA)) {
                    $hist[] = [
                        'ficha_tecnica_id'     => $f->id,
                        'costo_total_anterior' => $antes,
                        'costo_materiales'     => $mat,
                        'costo_mano_obra'      => $mo,
                        'costo_total'          => $c['costo_total'],
                        'motivo'               => mb_substr($motivo ?? 'Se cambió la receta', 0, 255),
                        'usuario_id'           => $usuario,
                        'created_at'           => now(),
                    ];
                }
            }

            self::actualizarEnBloque($filas);
            if ($hist) DB::table('ficha_costo_historial')->insert($hist);
        };

        $cols = ['id', 'costo_materiales', 'costo_mano_obra', 'costo_total'];
        if ($extras) array_push($cols, 'costo_desperdicio', 'costo_indirectos', 'pct_desperdicio');

        if ($ids !== null) {
            foreach (array_chunk($ids, 200) as $parte) {
                $procesar(DB::table('fichas_tecnicas')->whereIn('id', $parte)->get($cols));
            }
        } else {
            $q->select($cols)->chunk(200, function ($fichas) use ($procesar) {
                $procesar(collect($fichas));
            });
        }

        return $cambios;
    }

    /** UPDATE … SET col = CASE id WHEN … END: una consulta por cada 100 recetas. */
    private static function actualizarEnBloque(array $filas): void
    {
        foreach (array_chunk($filas, 100, true) as $parte) {
            $ids  = array_keys($parte);
            $cols = array_keys(reset($parte));
            $sets = [];
            $bind = [];
            foreach ($cols as $col) {
                $caso = "`{$col}` = CASE id";
                foreach ($parte as $id => $c) {
                    $caso .= ' WHEN ? THEN ?';
                    array_push($bind, $id, $c[$col]);
                }
                $sets[] = $caso . " ELSE `{$col}` END";
            }
            $sets[] = '`updated_at` = ?';
            $bind[] = now()->format('Y-m-d H:i:s');
            $bind   = array_merge($bind, $ids);

            DB::update('UPDATE `fichas_tecnicas` SET ' . implode(', ', $sets)
                . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $bind);
        }
    }

    public const MOTIVO_CREADA = 'Se creó la receta';

    /** Las columnas de desperdicio e indirectos (los esquemas de las pruebas no siempre las traen). */
    public static function hayExtras(): bool
    {
        return Esquema::columna('fichas_tecnicas', 'costo_desperdicio');
    }

    /**
     * Solo las recetas que no están archivadas. Toda lectura de fichas que alimente un costo
     * (cotizador, Márgenes, Finanzas, Qué fabricar) pasa por aquí: una receta archivada ya no
     * es la receta de nada.
     */
    public static function vigentes($query, string $alias = '')
    {
        if (! Esquema::columna('fichas_tecnicas', 'archivada_at')) return $query;

        return $query->whereNull(($alias !== '' ? $alias . '.' : '') . 'archivada_at');
    }
}
