<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InventarioConteoController extends Controller
{
    private function abierto(): ?object
    {
        return DB::table('inventario_conteos')->where('estado', 'abierto')->first();
    }

        /** Hay un ingreso finalizado después del último conteo finalizado (o nunca hubo conteo). */
    private function puedeAbrir(): bool
    {
        $ultimoConteo = DB::table('inventario_conteos')
            ->where('estado', 'finalizado')
            ->max('cerrado_at');

        $ingresos = DB::table('inventario_ingresos')->where('estado', 'finalizado');

        if ($ultimoConteo) {
            $ingresos->where('cerrado_at', '>', $ultimoConteo);
        }

        return $ingresos->exists();
    }

    private function bloqueo(): ?JsonResponse
    {
        if (!Auth::user()?->es_superadmin) {
            return response()->json(['message' => 'Solo el superadmin puede hacer conteos.'], 403);
        }

        $canal = \App\Models\Sucursal::find(session('sucursal_id'))->canal ?? 'normal';
        if ($canal !== 'normal') {
            return response()->json(['message' => 'Esta sucursal no maneja stock.'], 422);
        }

        return null;
    }

    /** Variantes de artículos activos de un tipo y talla. */
    private function variantes(int $subcategoria, string $talla)
    {
        return DB::connection('catalogo')->table('producto_variantes as v')
            ->join('productos as p', 'p.id', '=', 'v.producto_id')
            ->where('p.subcategoria_id', $subcategoria)
            ->where('p.activo', 1)
            ->where('v.talla', $talla);
    }

    private function datos(?object $conteo): array
    {
        if (!$conteo) {
            return ['conteo' => null, 'lineas' => [], 'contadas' => 0, 'total' => 0];
        }

        $lineas = DB::table('inventario_conteo_lineas')
            ->where('conteo_id', $conteo->id)
            ->orderBy('id')
            ->get()
            ->map(fn($l) => [
                'id' => (int) $l->id,
                'subcategoria_id' => (int) $l->subcategoria_id,
                'tipo' => $l->tipo,
                'categoria' => $l->categoria,
                'talla' => $l->talla === '.' ? 'Única' : $l->talla,
                'contada' => $l->cantidad_contada === null ? null : (int) $l->cantidad_contada,
            ]);

        return [
            'conteo' => ['id' => (int) $conteo->id, 'abierto_at' => $conteo->abierto_at],
            'lineas' => $lineas,
            'contadas' => $lineas->whereNotNull('contada')->count(),
            'total' => $lineas->count(),
        ];
    }

    public function estado(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        return response()->json($this->datos($this->abierto()) + ['puede_abrir' => $this->puedeAbrir()]);
    }

    /** Abre un conteo y arma la lista de todo lo que hay que contar. */
    public function abrir(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        if ($existente = $this->abierto()) {
            return response()->json($this->datos($existente));
        }

        if (DB::table('inventario_ingresos')->where('estado', 'abierto')->exists()) {
            return response()->json(['message' => 'Hay un ingreso abierto. Finalizalo o cancelalo primero.'], 422);
        }

        $canal = \App\Models\Sucursal::find(session('sucursal_id'))->canal ?? 'normal';

                if (!$this->puedeAbrir()) {
            return response()->json(['message' => 'Para hacer un conteo primero tiene que haber un ingreso de mercadería finalizado después del último conteo.'], 422);
        }
        $filas = DB::connection('catalogo')->table('subcategorias as s')
            ->join('categorias as c', 'c.id', '=', 's.categoria_id')
            ->join('productos as p', 'p.subcategoria_id', '=', 's.id')
            ->join('producto_variantes as v', 'v.producto_id', '=', 'p.id')
            ->where('c.canal', $canal)
            ->where('p.activo', 1)
            ->groupBy('s.id', 's.nombre', 'c.nombre', 'v.talla')
            ->orderBy('c.nombre')
            ->orderBy('s.nombre')
            ->orderBy('v.talla')
            ->select('s.id as subcategoria_id', 's.nombre as tipo', 'c.nombre as categoria', 'v.talla')
            ->get();

        if ($filas->isEmpty()) {
            return response()->json(['message' => 'No hay artículos para contar.'], 422);
        }

        $conteo = DB::transaction(function () use ($filas) {
            $id = DB::table('inventario_conteos')->insertGetId([
                'user_id' => Auth::id(),
                'estado' => 'abierto',
                'abierto_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lineas = $filas->map(fn($f) => [
                'conteo_id' => $id,
                'subcategoria_id' => $f->subcategoria_id,
                'tipo' => $f->tipo,
                'categoria' => $f->categoria,
                'talla' => $f->talla,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all();

            foreach (array_chunk($lineas, 200) as $grupo) {
                DB::table('inventario_conteo_lineas')->insert($grupo);
            }

            return DB::table('inventario_conteos')->where('id', $id)->first();
        });

        return response()->json($this->datos($conteo));
    }

    /** Guarda lo contado en una fila y anota el stock esperado en ese momento. */
    public function contar(Request $request, int $linea): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $data = $request->validate(['cantidad' => 'required|integer|min:0|max:100000']);

        $conteo = $this->abierto();
        if (!$conteo) {
            return response()->json(['message' => 'No hay un conteo abierto.'], 422);
        }

        $fila = DB::table('inventario_conteo_lineas')
            ->where('id', $linea)
            ->where('conteo_id', $conteo->id)
            ->first();

        if (!$fila) {
            return response()->json(['message' => 'Fila no encontrada.'], 404);
        }

        $esperado = (int) $this->variantes($fila->subcategoria_id, $fila->talla)->sum('v.stock');

        DB::table('inventario_conteo_lineas')->where('id', $fila->id)->update([
            'stock_esperado' => $esperado,
            'cantidad_contada' => $data['cantidad'],
            'diferencia' => $data['cantidad'] - $esperado,
            'updated_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    /** Finaliza: ajusta en el stock real solo las diferencias. */
    public function finalizar(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $conteo = $this->abierto();
        if (!$conteo) {
            return response()->json(['message' => 'No hay un conteo abierto.'], 422);
        }

        $lineas = DB::table('inventario_conteo_lineas')
            ->where('conteo_id', $conteo->id)
            ->orderBy('id')
            ->get();

        $faltan = $lineas->whereNull('cantidad_contada')->count();
        if ($faltan > 0) {
            return response()->json(['message' => "Faltan {$faltan} filas por contar."], 422);
        }

        $cat = DB::connection('catalogo');
        $faltantes = 0;
        $sobrantes = 0;
        $diferencias = [];
        $avisos = [];

        DB::beginTransaction();
        $cat->beginTransaction();

        try {
            foreach ($lineas as $l) {
                $dif = (int) $l->diferencia;
                if ($dif === 0) {
                    continue;
                }

                $nombre = "{$l->tipo} · {$l->categoria}, talla " . ($l->talla === '.' ? 'Única' : $l->talla);

                $variantes = $this->variantes($l->subcategoria_id, $l->talla)
                    ->orderByDesc('v.stock')
                    ->select('v.id', 'v.stock')
                    ->lockForUpdate()
                    ->get();

                if ($dif > 0) {
                    $sobrantes += $dif;

                    if ($variantes->isEmpty()) {
                        $avisos[] = "{$nombre}: no se sumó, ya no hay artículos activos.";
                    } else {
                        $cat->table('producto_variantes')
                            ->where('id', $variantes->first()->id)
                            ->increment('stock', $dif);
                    }
                } else {
                    $faltantes += -$dif;
                    $porBajar = -$dif;

                    foreach ($variantes as $v) {
                        $baja = min($porBajar, max(0, (int) $v->stock));
                        if ($baja > 0) {
                            $cat->table('producto_variantes')->where('id', $v->id)->decrement('stock', $baja);
                            $porBajar -= $baja;
                        }
                    }

                    if ($porBajar > 0) {
                        $avisos[] = "{$nombre}: no se pudieron descontar {$porBajar}, ya no había stock.";
                    }
                }

                DB::table('inventario_conteo_lineas')->where('id', $l->id)->update([
                    'stock_despues' => (int) $this->variantes($l->subcategoria_id, $l->talla)->sum('v.stock'),
                    'updated_at' => now(),
                ]);

                $diferencias[] = ['nombre' => $nombre, 'diferencia' => $dif];
            }

            DB::table('inventario_conteos')->where('id', $conteo->id)->update([
                'estado' => 'finalizado',
                'total_faltantes' => $faltantes,
                'total_sobrantes' => $sobrantes,
                'cerrado_at' => now(),
                'updated_at' => now(),
            ]);

            $cat->commit();
            DB::commit();
        } catch (\Throwable $e) {
            try { $cat->rollBack(); } catch (\Throwable $x) {}
            try { DB::rollBack(); } catch (\Throwable $x) {}

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'faltantes' => $faltantes,
            'sobrantes' => $sobrantes,
            'diferencias' => $diferencias,
            'avisos' => $avisos,
        ]);
    }

    public function cancelar(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $conteo = $this->abierto();
        if (!$conteo) {
            return response()->json(['message' => 'No hay un conteo abierto.'], 422);
        }

        DB::table('inventario_conteos')->where('id', $conteo->id)->update([
            'estado' => 'cancelado',
            'cerrado_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }
}