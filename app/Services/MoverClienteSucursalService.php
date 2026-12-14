<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MoverClienteSucursalService
{
    private const TABLA_RESPALDO = 'respaldo_mover_sucursal';

    /** Llamar ANTES de abrir la transacción: en MySQL, crear una tabla confirma lo pendiente. */
    public function asegurarTablaRespaldo(): void
    {
        if (Schema::hasTable(self::TABLA_RESPALDO)) {
            return;
        }

        Schema::create(self::TABLA_RESPALDO, function (Blueprint $t) {
            $t->id();
            $t->string('lote', 60)->index();
            $t->string('tabla', 60);
            $t->unsignedBigInteger('registro_id');
            $t->longText('datos');
            $t->timestamp('revertido_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    /** Pasa todas las cuentas del cliente a la sucursal destino. Llamar DENTRO de una transacción. */
    public function mover(int $clienteId, int $origen, int $destino): void
    {
        $lote = now()->format('Ymd_His') . "_c{$clienteId}_{$origen}a{$destino}";

        // Mismo bloqueo que usa OperacionService, para no repetir números de recibo
        DB::table('sucursales')->where('id', $destino)->lockForUpdate()->first();

        $this->respaldar($lote, 'clientes', $clienteId, ['sucursal_id' => $origen]);

        // Operaciones: cambian de sucursal y toman número nuevo, en el orden en que se hicieron
        $numero = (int) DB::table('operaciones')->where('sucursal_id', $destino)->max('numero');

        $operaciones = DB::table('operaciones')
            ->where('cliente_id', $clienteId)
            ->where('sucursal_id', '<>', $destino)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'sucursal_id', 'numero']);

        foreach ($operaciones as $o) {
            $this->respaldar($lote, 'operaciones', $o->id, [
                'sucursal_id' => $o->sucursal_id,
                'numero' => $o->numero,
            ]);

            DB::table('operaciones')->where('id', $o->id)->update([
                'sucursal_id' => $destino,
                'numero' => ++$numero,
            ]);
        }

        // El resto solo cambia de sucursal
               foreach (['facturas', 'apartados', 'reservas', 'recibo_envios', 'ajustes_saldo'] as $tabla) {
            $filas = DB::table($tabla)
                ->where('cliente_id', $clienteId)
                ->where('sucursal_id', '<>', $destino)
                ->get(['id', 'sucursal_id']);

            foreach ($filas as $f) {
                $this->respaldar($lote, $tabla, $f->id, ['sucursal_id' => $f->sucursal_id]);
                DB::table($tabla)->where('id', $f->id)->update(['sucursal_id' => $destino]);
            }
        }
    }

    private function respaldar(string $lote, string $tabla, int $id, array $datos): void
    {
        DB::table(self::TABLA_RESPALDO)->insert([
            'lote' => $lote,
            'tabla' => $tabla,
            'registro_id' => $id,
            'datos' => json_encode($datos),
            'created_at' => now(),
        ]);
    }
}