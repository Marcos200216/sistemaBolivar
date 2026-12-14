<?php

namespace App\Console\Commands;

use App\Services\MoverClienteSucursalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AlinearClientesSucursal extends Command
{
    protected $signature = 'alinear:clientes-sucursal
        {--apply : mover de verdad (sin esto es solo vista previa)}
        {--confirmar-bd= : nombre de la BD, obligatorio con --apply}';

    protected $description = 'Pasa las cuentas desfasadas a la sucursal actual de cada cliente';

    public function handle(MoverClienteSucursalService $mover): int
    {
        $tablas = ['facturas', 'operaciones', 'apartados', 'reservas', 'recibo_envios', 'ajustes_saldo'];

        $clientes = DB::table('clientes as c')
            ->where(function ($q) use ($tablas) {
                foreach ($tablas as $tabla) {
                    $q->orWhereExists(function ($s) use ($tabla) {
                        $s->select(DB::raw(1))->from("{$tabla} as x")
                            ->whereColumn('x.cliente_id', 'c.id')
                            ->whereColumn('x.sucursal_id', '<>', 'c.sucursal_id');
                    });
                }
            })
            ->orderBy('c.sucursal_id')
            ->orderBy('c.nombre')
            ->get(['c.id', 'c.codigo', 'c.nombre', 'c.sucursal_id', 'c.saldo_actual']);

        $sucursales = DB::table('sucursales')->pluck('nombre', 'id');
        $filas = [];

        foreach ($clientes as $c) {
            $fuera = fn (string $tabla) => DB::table($tabla)
                ->where('cliente_id', $c->id)
                ->where('sucursal_id', '<>', $c->sucursal_id);

            $desde = $fuera('facturas')->pluck('sucursal_id')
                ->merge($fuera('operaciones')->pluck('sucursal_id'))
                ->unique()
                ->map(fn ($id) => $sucursales[$id] ?? $id)
                ->implode(', ');

            $filas[] = [
                $c->codigo,
                $c->nombre,
                $sucursales[$c->sucursal_id] ?? $c->sucursal_id,
                $desde,
                $fuera('facturas')->count(),
                $fuera('operaciones')->count(),
                $c->saldo_actual,
            ];
        }

        $this->table(['Código', 'Cliente', 'Está en', 'Tiene cuentas en', 'Facturas', 'Operaciones', 'Saldo'], $filas);
        $this->line('Clientes: ' . count($filas));

        if (!$this->option('apply')) {
            $this->info('Vista previa. No se cambió nada.');
            return 0;
        }

        $bd = DB::connection()->getDatabaseName();
        if ($this->option('confirmar-bd') !== $bd) {
            $this->error("Con --apply hay que pasar --confirmar-bd={$bd}");
            return 1;
        }

        $repetidos = fn () => DB::table('operaciones')
            ->select('sucursal_id', 'numero')
            ->groupBy('sucursal_id', 'numero')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();

        $mover->asegurarTablaRespaldo();
        $antes = $repetidos();

        DB::transaction(function () use ($clientes, $mover, $repetidos, $antes) {
            foreach ($clientes as $c) {
                $mover->mover((int) $c->id, (int) $c->sucursal_id, (int) $c->sucursal_id);
            }

            if ($repetidos() > $antes) {
                throw new \RuntimeException('Quedaron números de recibo repetidos. No se cambió nada.');
            }
        });

        $this->info('Listo. Cuentas movidas.');
        return 0;
    }
}