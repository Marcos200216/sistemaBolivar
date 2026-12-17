<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InventarioHistorialController extends Controller
{
    private function soloSuperadmin()
    {
        if (!Auth::user()?->es_superadmin) {
            return response()->json(['message' => 'Solo el superadmin puede ver el historial.'], 403);
        }
        return null;
    }

    public function lista(Request $request)
    {
        if ($r = $this->soloSuperadmin()) {
            return $r;
        }

        $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date',
        ]);
        $desde = $request->query('desde');
        $hasta = $request->query('hasta');

        $conteos = DB::table('inventario_conteos as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.estado', 'finalizado')
            ->orderBy('c.cerrado_at')
            ->select('c.id', 'c.abierto_at', 'c.cerrado_at', 'c.total_faltantes', 'c.total_sobrantes', 'u.name as usuario')
            ->get();

        $ingresos = DB::table('inventario_ingresos')
            ->where('estado', 'finalizado')
            ->orderBy('cerrado_at')
            ->get();

        $items = collect();
        $prevCierre = null;

        foreach ($conteos as $c) {
            $ings = $ingresos->filter(function ($i) use ($prevCierre, $c) {
                return ($prevCierre === null || $i->cerrado_at > $prevCierre) && $i->cerrado_at <= $c->cerrado_at;
            });

            $items->push([
                'corte'      => (string) $c->id,
                'en_curso'   => false,
                'inicio'     => $ings->count() ? $ings->min('abierto_at') : $c->abierto_at,
                'fin'        => $c->cerrado_at,
                'ingresos'   => $ings->count(),
                'unidades'   => (int) $ings->sum('total_unidades'),
                'faltantes'  => (int) $c->total_faltantes,
                'sobrantes'  => (int) $c->total_sobrantes,
                'usuario'    => $c->usuario,
            ]);
            $prevCierre = $c->cerrado_at;
        }

        $pendientes = $ingresos->filter(fn ($i) => $prevCierre === null || $i->cerrado_at > $prevCierre);
        if ($pendientes->count()) {
            $items->push([
                'corte'      => 'actual',
                'en_curso'   => true,
                'inicio'     => $pendientes->min('abierto_at'),
                'fin'        => null,
                'ingresos'   => $pendientes->count(),
                'unidades'   => (int) $pendientes->sum('total_unidades'),
                'faltantes'  => null,
                'sobrantes'  => null,
                'usuario'    => null,
            ]);
        }

        $items = $items->filter(function ($it) use ($desde, $hasta) {
            $ref = substr($it['fin'] ?? $it['inicio'], 0, 10);
            if ($desde && $ref < $desde) return false;
            if ($hasta && $ref > $hasta) return false;
            return true;
        })->sortByDesc(fn ($it) => $it['fin'] ?? '9999-12-31')->values();

        return response()->json(['items' => $items]);
    }

    public function detalle(string $corte)
    {
        if ($r = $this->soloSuperadmin()) {
            return $r;
        }

        $conteo = null;
        $conteoLineas = [];

        if ($corte === 'actual') {
            $ultimo = DB::table('inventario_conteos')->where('estado', 'finalizado')->max('cerrado_at');
            $q = DB::table('inventario_ingresos as i')
                ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
                ->where('i.estado', 'finalizado');
            if ($ultimo) $q->where('i.cerrado_at', '>', $ultimo);
        } else {
            $conteo = DB::table('inventario_conteos as c')
                ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
                ->where('c.id', (int) $corte)
                ->where('c.estado', 'finalizado')
                ->select('c.*', 'u.name as usuario')
                ->first();
            if (!$conteo) {
                return response()->json(['message' => 'No se encontró el corte.'], 404);
            }
            $conteoLineas = DB::table('inventario_conteo_lineas')
                ->where('conteo_id', $conteo->id)
                ->orderBy('categoria')->orderBy('tipo')->orderBy('talla')
                ->get();

            $prev = DB::table('inventario_conteos')
                ->where('estado', 'finalizado')
                ->where('cerrado_at', '<', $conteo->cerrado_at)
                ->max('cerrado_at');

            $q = DB::table('inventario_ingresos as i')
                ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
                ->where('i.estado', 'finalizado')
                ->where('i.cerrado_at', '<=', $conteo->cerrado_at);
            if ($prev) $q->where('i.cerrado_at', '>', $prev);
        }

        $ingresos = $q->orderBy('i.cerrado_at')->select('i.*', 'u.name as usuario')->get();

        foreach ($ingresos as $ing) {
            $ing->lineas = DB::table('inventario_ingreso_lineas')
                ->where('ingreso_id', $ing->id)
                ->orderBy('categoria')->orderBy('tipo')->orderBy('talla')
                ->get();
        }

        return response()->json([
            'corte'        => $corte,
            'ingresos'     => $ingresos,
            'conteo'       => $conteo,
            'conteo_lineas' => $conteoLineas,
        ]);
    }
}