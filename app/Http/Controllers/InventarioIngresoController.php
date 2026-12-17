<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InventarioIngresoController extends Controller
{
    /** Ingreso abierto (solo puede haber uno a la vez para las 4 Azur). */
    private function abierto(): ?object
    {
        return DB::table('inventario_ingresos')->where('estado', 'abierto')->first();
    }

    /** Solo superadmin y solo en canal Azur. Devuelve una respuesta de error o null si todo bien. */
    private function bloqueo(): ?JsonResponse
    {
        if (!Auth::user()?->es_superadmin) {
            return response()->json(['message' => 'Solo el superadmin puede hacer ingresos.'], 403);
        }

        $canal = \App\Models\Sucursal::find(session('sucursal_id'))->canal ?? 'normal';
        if ($canal !== 'normal') {
            return response()->json(['message' => 'Esta sucursal no maneja stock.'], 422);
        }

        return null;
    }

    private function datos(?object $ingreso): array
    {
        if (!$ingreso) {
            return ['ingreso' => null, 'lineas' => [], 'total' => 0];
        }

        $lineas = DB::table('inventario_ingreso_lineas')
            ->where('ingreso_id', $ingreso->id)
            ->orderBy('id')
            ->get()
            ->map(fn($l) => [
                'id' => (int) $l->id,
                'subcategoria_id' => (int) $l->subcategoria_id,
                'tipo' => $l->tipo,
                'categoria' => $l->categoria,
                'talla' => $l->talla === '.' ? 'Única' : $l->talla,
                'talla_real' => $l->talla,
                'cantidad' => (int) $l->cantidad,
            ]);

        return [
            'ingreso' => [
                'id' => (int) $ingreso->id,
                'abierto_at' => $ingreso->abierto_at,
            ],
            'lineas' => $lineas,
            'total' => (int) $lineas->sum('cantidad'),
        ];
    }

    /** Estado actual: el ingreso abierto con sus líneas (o ingreso = null). */
    public function estado(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        return response()->json($this->datos($this->abierto()));
    }

    /** Abre un ingreso. Si ya hay uno abierto, devuelve ese mismo. */
    public function abrir(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        if (DB::table('inventario_conteos')->where('estado', 'abierto')->exists()) { return response()->json(['message' => 'Hay un conteo abierto. Finalizalo o cancelalo primero.'], 422); } $ingreso = DB::transaction(function () {
            $existente = DB::table('inventario_ingresos')
                ->where('estado', 'abierto')
                ->lockForUpdate()
                ->first();

            if ($existente) {
                return $existente;
            }

            $id = DB::table('inventario_ingresos')->insertGetId([
                'user_id' => Auth::id(),
                'estado' => 'abierto',
                'total_unidades' => 0,
                'abierto_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('inventario_ingresos')->where('id', $id)->first();
        });

        return response()->json($this->datos($ingreso));
    }

    /** Suma una cantidad a un tipo y talla (queda como borrador, NO toca el stock). */
    public function sumar(Request $request): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $data = $request->validate([
            'subcategoria_id' => 'required|integer',
            'talla' => 'required|string|max:30',
            'cantidad' => 'required|integer|min:1|max:100000',
        ]);

        $ingreso = $this->abierto();
        if (!$ingreso) {
            return response()->json(['message' => 'No hay un ingreso abierto.'], 422);
        }

        $canal = \App\Models\Sucursal::find(session('sucursal_id'))->canal ?? 'normal';

        $tipo = DB::connection('catalogo')->table('subcategorias as s')
            ->join('categorias as c', 'c.id', '=', 's.categoria_id')
            ->where('s.id', $data['subcategoria_id'])
            ->where('c.canal', $canal)
            ->select('s.nombre as tipo', 'c.nombre as categoria')
            ->first();

        if (!$tipo) {
            return response()->json(['message' => 'Tipo no encontrado.'], 404);
        }

        // Tiene que existir esa talla en artículos activos del tipo
        $hayTalla = DB::connection('catalogo')->table('producto_variantes as v')
            ->join('productos as p', 'p.id', '=', 'v.producto_id')
            ->where('p.subcategoria_id', $data['subcategoria_id'])
            ->where('p.activo', 1)
            ->where('v.talla', $data['talla'])
            ->exists();

        if (!$hayTalla) {
            return response()->json([
                'message' => 'Esa talla no existe en artículos activos de este tipo.',
            ], 422);
        }

        DB::transaction(function () use ($ingreso, $data, $tipo) {
            $linea = DB::table('inventario_ingreso_lineas')
                ->where('ingreso_id', $ingreso->id)
                ->where('subcategoria_id', $data['subcategoria_id'])
                ->where('talla', $data['talla'])
                ->lockForUpdate()
                ->first();

            if ($linea) {
                DB::table('inventario_ingreso_lineas')
                    ->where('id', $linea->id)
                    ->update([
                        'cantidad' => $linea->cantidad + $data['cantidad'],
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('inventario_ingreso_lineas')->insert([
                    'ingreso_id' => $ingreso->id,
                    'subcategoria_id' => $data['subcategoria_id'],
                    'tipo' => $tipo->tipo,
                    'categoria' => $tipo->categoria,
                    'talla' => $data['talla'],
                    'cantidad' => $data['cantidad'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json($this->datos($ingreso));
    }

    /** Quita una línea del ingreso abierto (por si te equivocaste). */
    public function quitar(int $linea): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $ingreso = $this->abierto();
        if (!$ingreso) {
            return response()->json(['message' => 'No hay un ingreso abierto.'], 422);
        }

        DB::table('inventario_ingreso_lineas')
            ->where('id', $linea)
            ->where('ingreso_id', $ingreso->id)
            ->delete();

        return response()->json($this->datos($ingreso));
    }

    /** Finaliza: ahora sí sube el stock real (a la variante con más stock de cada tipo y talla). */
    public function finalizar(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $ingreso = $this->abierto();
        if (!$ingreso) {
            return response()->json(['message' => 'No hay un ingreso abierto.'], 422);
        }

        $lineas = DB::table('inventario_ingreso_lineas')
            ->where('ingreso_id', $ingreso->id)
            ->orderBy('id')
            ->get();

        if ($lineas->isEmpty()) {
            return response()->json(['message' => 'Todavía no sumaste nada.'], 422);
        }

        $cat = DB::connection('catalogo');

        DB::beginTransaction();
        $cat->beginTransaction();

        try {
            $total = 0;

            foreach ($lineas as $l) {
                $base = fn() => $cat->table('producto_variantes as v')
                    ->join('productos as p', 'p.id', '=', 'v.producto_id')
                    ->where('p.subcategoria_id', $l->subcategoria_id)
                    ->where('p.activo', 1)
                    ->where('v.talla', $l->talla);

                $variante = $base()->orderByDesc('v.stock')->select('v.id')->lockForUpdate()->first();

                if (!$variante) {
                    throw new \RuntimeException(
                        "Ya no hay artículos activos para «{$l->tipo}» talla {$l->talla}."
                    );
                }

                $cat->table('producto_variantes')
                    ->where('id', $variante->id)
                    ->increment('stock', $l->cantidad);

                $stockDespues = (int) $base()->sum('v.stock');

                DB::table('inventario_ingreso_lineas')
                    ->where('id', $l->id)
                    ->update([
                        'variante_id' => $variante->id,
                        'stock_despues' => $stockDespues,
                        'updated_at' => now(),
                    ]);

                $total += (int) $l->cantidad;
            }

            DB::table('inventario_ingresos')
                ->where('id', $ingreso->id)
                ->update([
                    'estado' => 'finalizado',
                    'total_unidades' => $total,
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

        return response()->json(['ok' => true, 'total' => $total]);
    }

    /** Cancela el ingreso abierto: no se mueve ningún stock. */
    public function cancelar(): JsonResponse
    {
        if ($r = $this->bloqueo()) {
            return $r;
        }

        $ingreso = $this->abierto();
        if (!$ingreso) {
            return response()->json(['message' => 'No hay un ingreso abierto.'], 422);
        }

        DB::table('inventario_ingresos')
            ->where('id', $ingreso->id)
            ->update([
                'estado' => 'cancelado',
                'cerrado_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json(['ok' => true]);
    }
}