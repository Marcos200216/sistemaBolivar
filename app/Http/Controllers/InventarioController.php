<?php

namespace App\Http\Controllers;

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\Sucursal;
use Illuminate\Http\Request;

class InventarioController extends Controller
{
    public function index(Request $request)
    {
        if ($request->wantsJson()) {
            $canal = $this->canalActual();

            $query = Producto::with(['variantes', 'subcategoria'])
                ->whereHas('subcategoria.categoria', fn($q) => $q->where('canal', $canal));

            if ($busqueda = $request->query('busqueda')) {
                $query->where(function ($q) use ($busqueda) {
                    $q->where('nombre', 'like', "%{$busqueda}%")
                      ->orWhere('codigo', 'like', "%{$busqueda}%");
                });
            }

            if ($subcategoriaId = $request->query('subcategoria_id')) {
                $query->where('subcategoria_id', $subcategoriaId);
            }

            return response()->json([
    'canal' => $canal,
    'productos' => $query->orderBy('nombre')->paginate(20)->withQueryString(),
    'categorias' => Categoria::where('canal', $canal)->with('subcategorias')->orderBy('orden')->get(),
]);
        }

        return view('admin.inventario');
    }

    /**
     * Inventario agrupado por tipo (subcategoría): un renglón por tipo con la suma de stock
     * de todos sus artículos activos. Pensado para Azur; en Guana el stock no se mueve.
     */
    public function tipos(Request $request)
    {
        $canal = $this->canalActual();
        $busqueda = trim((string) $request->query('busqueda', ''));

        $query = \Illuminate\Support\Facades\DB::connection('catalogo')->table('subcategorias as s')
            ->join('categorias as c', 'c.id', '=', 's.categoria_id')
            ->leftJoin('productos as p', function ($j) {
                $j->on('p.subcategoria_id', '=', 's.id')->where('p.activo', 1);
            })
            ->leftJoin('producto_variantes as v', 'v.producto_id', '=', 'p.id')
            ->where('c.canal', $canal)
            ->where('c.activo', 1);

        foreach (preg_split('/\s+/', $busqueda, -1, PREG_SPLIT_NO_EMPTY) as $palabra) {
            $query->where(function ($w) use ($palabra) {
                $w->where('s.nombre', 'like', "%{$palabra}%")
                    ->orWhere('c.nombre', 'like', "%{$palabra}%");
            });
        }

        $tipos = $query
            ->groupBy('s.id', 's.nombre', 'c.id', 'c.nombre', 'c.orden')
            ->selectRaw('s.id as id, s.nombre as subcategoria, c.id as categoria_id, c.nombre as categoria, count(distinct p.id) as articulos, coalesce(sum(v.stock), 0) as stock')
            ->orderBy('c.orden')
            ->orderBy('s.nombre')
            ->get()
            ->map(fn($t) => [
                'id' => (int) $t->id,
                'subcategoria' => $t->subcategoria,
                'categoria_id' => (int) $t->categoria_id,
                'categoria' => $t->categoria,
                'articulos' => (int) $t->articulos,
                'stock' => (int) $t->stock,
            ]);

        return response()->json([
            'canal' => $canal,
            'tipos' => $tipos,
            'stock_total' => $tipos->sum('stock'),
        ]);
    }

        /**
     * Tallas de un tipo (subcategoría) con su stock, solo artículos activos.
     * Orden: números de menor a mayor, luego S, M, L..., y al final "Única".
     */
    public function tallasDeTipo(int $subcategoria)
    {
        $filas = \Illuminate\Support\Facades\DB::connection('catalogo')->table('producto_variantes as v')
            ->join('productos as p', 'p.id', '=', 'v.producto_id')
            ->join('subcategorias as s', 's.id', '=', 'p.subcategoria_id')
            ->join('categorias as c', 'c.id', '=', 's.categoria_id')
            ->where('p.subcategoria_id', $subcategoria)
            ->where('p.activo', 1)
            ->where('c.canal', $this->canalActual())
            ->groupBy('v.talla')
            ->selectRaw('v.talla as talla, sum(v.stock) as stock')
            ->get();

        $letras = ['XS' => 1, 'S' => 2, 'M' => 3, 'L' => 4, 'XL' => 5, '2XL' => 6, '3XL' => 7, '4XL' => 8];
        $orden = function ($fila) use ($letras) {
            $talla = strtoupper(trim((string) $fila->talla));
            if ($talla === '.') {
                return 3000;
            }
            if (isset($letras[$talla])) {
                return 1000 + $letras[$talla];
            }
            if (preg_match('/^\d/', $talla)) {
                return (float) $talla + (str_contains($talla, '1/2') ? 0.5 : 0);
            }
            return 2000;
        };

        return response()->json($filas->sortBy($orden)->values()->map(fn($f) => [
            'talla' => (string) $f->talla,
            'stock' => (int) $f->stock,
        ]));
    }

        /**
     * Suma cantidad a un tipo (subcategoría), solo en Azur.
     * La cantidad se agrega a la variante del tipo con MÁS stock,
     * igual que las ventas descuentan de esa misma variante.
     */
    public function sumarPorTipo(Request $request, int $subcategoria)
    {
        if ($this->canalActual() !== 'normal') {
            return response()->json(['message' => 'Esta sucursal no maneja stock.'], 422);
        }

        $data = $request->validate([
            'cantidad' => 'required|integer|min:1|max:100000',
        ]);

        $db = \Illuminate\Support\Facades\DB::connection('catalogo');

        // El tipo tiene que existir y ser del canal de esta sucursal
        $existe = $db->table('subcategorias as s')
            ->join('categorias as c', 'c.id', '=', 's.categoria_id')
            ->where('s.id', $subcategoria)
            ->where('c.canal', $this->canalActual())
            ->exists();

        if (!$existe) {
            return response()->json(['message' => 'Tipo no encontrado.'], 404);
        }

        $stockTipo = $db->transaction(function () use ($db, $subcategoria, $data) {
            $variante = $db->table('producto_variantes as v')
                ->join('productos as p', 'p.id', '=', 'v.producto_id')
                ->where('p.subcategoria_id', $subcategoria)
                ->where('p.activo', 1)
                ->orderByDesc('v.stock')
                ->select('v.id')
                ->lockForUpdate()
                ->first();

            if (!$variante) {
                return null;
            }

            $db->table('producto_variantes')
                ->where('id', $variante->id)
                ->increment('stock', $data['cantidad']);

            return (int) $db->table('producto_variantes as v')
                ->join('productos as p', 'p.id', '=', 'v.producto_id')
                ->where('p.subcategoria_id', $subcategoria)
                ->where('p.activo', 1)
                ->sum('v.stock');
        });

        if ($stockTipo === null) {
            return response()->json([
                'message' => 'Este tipo no tiene artículos activos donde sumar la cantidad.',
            ], 422);
        }

        return response()->json(['ok' => true, 'stock' => $stockTipo]);
    }

    public function update(Request $request, Producto $producto)
{
    $data = $request->validate([
        'nombre' => 'required|string|max:255',
        'codigo' => 'nullable|string|max:50|unique:catalogo.productos,codigo,' . $producto->id,
        'precio' => 'nullable|numeric|min:0',
        'variantes' => 'array',
        'variantes.*.id' => 'required|integer|exists:catalogo.producto_variantes,id',
        'variantes.*.stock' => 'required|integer|min:0',
    ]);

    $producto->update([
    'nombre' => $data['nombre'],
    'codigo' => $data['codigo'] ?? null,
    'precio' => $data['precio'] ?? null,
]);

// Guana tiene stock infinito: nunca se toca stock desde acá
if ($this->canalActual() === 'normal') {
    foreach ($data['variantes'] ?? [] as $v) {
        ProductoVariante::where('id', $v['id'])
            ->where('producto_id', $producto->id)
            ->update(['stock' => $v['stock']]);
    }
}

    return response()->json($producto->fresh('variantes'));
}

public function alternarActivo(Producto $producto)
{
    $producto->update(['activo' => !$producto->activo]);
    return response()->json($producto->fresh());
}

public function destroy(Producto $producto)
{
    $tieneStock = $producto->variantes()->where('stock', '>', 0)->exists();

    if ($tieneStock) {
        return response()->json([
            'mensaje' => 'No se puede eliminar: el producto todavía tiene stock en alguna variante. Dejalo en 0 primero.',
        ], 422);
    }

    $producto->variantes()->delete();
    $producto->delete();

    return response()->json(['ok' => true]);
}

    protected function canalActual(): string
    {
        return Sucursal::find(session('sucursal_id'))->canal ?? 'normal';
    }
}