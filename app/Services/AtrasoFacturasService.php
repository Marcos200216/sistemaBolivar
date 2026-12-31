<?php
// app/Services/AtrasoFacturasService.php

namespace App\Services;

use App\Enums\EstadoFactura;
use App\Models\Abono;
use App\Models\Cliente;
use App\Models\Descuento;
use App\Models\Devolucion;
use App\Models\Factura;
use App\Models\Operacion;
use App\Models\Sucursal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Atraso, facturas nuevas y migradas.
 *  - Guana (mayorista): vence a los `plazo` días de la fecha de la factura (15/30/45; 0 => 30).
 *  - Azur: vence siempre a los 30 días, sin importar el plazo elegido.
 *
 * Saldo pendiente:
 *  - Nueva:    total − abonos − devoluciones − descuentos.
 *  - Migrada:  saldo_migrado − (abonos, devoluciones y descuentos del sistema nuevo).
 *              Los abonos migrados (operacion_id nulo) NO se restan: saldo_migrado ya los trae.
 *  - TOPE:     lo pendiente de un cliente nunca supera su saldo real (saldo_actual; en el recibo,
 *              el saldo_final de esa visita). Hay abonos del sistema nuevo sin factura_id que no
 *              se pueden ligar a una factura; el exceso se descuenta de las facturas más viejas.
 *
 * vencidas():    RECIBO. Facturas vencidas con saldo al momento de una visita (no cambia al reimprimir).
 * referencias(): LISTAS (Rutas, Dashboard, Reportes). Cliente atrasado = tiene alguna factura
 *                vencida con saldo Y su último abono real fue hace más de 30 días (o nunca abonó).
 *                Si abona, sale de la lista; a los 30 días sin abonar vuelve a salir.
 * No depende del Global Scope.
 */
class AtrasoFacturasService
{
    public const PLAZO_AZUR = 30;
    public const DIAS_SIN_ABONAR = 30;

    public function plazoDe(Factura $f, string $canal): int
    {
        if ($canal === 'mayorista') {
            return (int) $f->plazo > 0 ? (int) $f->plazo : self::PLAZO_AZUR;
        }

        return self::PLAZO_AZUR;
    }

    public function canalDeSucursal(?int $sucursalId): string
    {
        $canal = ($sucursalId ? Sucursal::find($sucursalId)?->canal : null) ?? 'normal';

        return $canal instanceof \BackedEnum ? $canal->value : (string) $canal;
    }

    /** Recibo: facturas vencidas al momento de $operacion. */
       /** Vence a los `plazo` días de lo más reciente entre la factura y el último abono. */
    private function venceDe(Carbon $fecha, int $plazo, $ultimoAbono): Carbon
    {
        $desde = $fecha->copy();

        if ($ultimoAbono) {
            $abono = Carbon::parse($ultimoAbono)->startOfDay();
            if ($abono->gt($desde)) {
                $desde = $abono;
            }
        }

        return $desde->addDays($plazo);
    }

    /** Recibo: facturas vencidas al momento de $operacion. */
    public function vencidas(Operacion $operacion, Cliente $cliente, string $canal): array
    {
        $referencia = Carbon::parse($operacion->fecha ?? $operacion->created_at)->startOfDay();

        $ultimo = $this->ultimosAbonos([$cliente->id], $operacion->id)[$cliente->id] ?? null;

        $facturas = $this->facturas([$cliente->id], [EstadoFactura::Credito->value, EstadoFactura::Saldada->value])
            ->filter(fn ($f) => $f->operacion_id === null || $f->operacion_id <= $operacion->id)
            ->values();

        // Tope: lo que el cliente debía al terminar esta visita
        $saldos = [$cliente->id => $this->centimos($operacion->saldo_final)];
        $pendientes = $this->pendientes($facturas, $operacion->id, $saldos);
                $porFactura = $canal === 'mayorista'
            ? $this->abonosPorFactura($facturas->pluck('id')->all(), $operacion->id)
            : null;

        $filas = [];
        foreach ($facturas as $f) {
            $pendiente = $pendientes[$f->id] ?? 0;
            $fecha = $this->fechaDe($f);
            if ($pendiente <= 0 || !$fecha) {
                continue;
            }

            $plazo = $this->plazoDe($f, $canal);
                  $vence = $porFactura !== null ? $this->venceConAbonos($fecha, $plazo, $porFactura[$f->id] ?? []) : $this->venceDe($fecha, $plazo, $ultimo);

            if ($referencia->lte($vence)) {
                continue; // todavía no vence
            }

            $filas[] = [
                                'factura_id' => $f->id,
                'numero' => $f->operacion_id ? $f->operacion?->numero : $f->factura_id_legacy,
                'fecha' => $fecha->format('d/m/Y'),
                'vence' => $vence->format('d/m/Y'),
                'plazo' => $plazo,
                'pendiente' => round($pendiente / 100, 2),
                'dias' => (int) $vence->diffInDays($referencia) + ($porFactura === null ? $plazo : 0),
            ];
        }

        usort($filas, fn ($a, $b) => $b['dias'] <=> $a['dias']);

        return $filas;
    }

    /**
     * Listas: clientes que pasaron el plazo sin abonar y todavía deben.
     * @return Collection  cliente_id => Carbon (desde cuándo está atrasado), del más antiguo al más reciente.
     */
    public function referencias(Collection $clientes): Collection
    {
        $hoy = now()->startOfDay();
        $res = collect();

        foreach ($clientes->groupBy(fn ($c) => $c->sucursal_id ?? session('sucursal_id')) as $sucursalId => $grupo) {
            $canal = $this->canalDeSucursal($sucursalId ? (int) $sucursalId : null);

            foreach ($grupo->pluck('id')->unique()->chunk(500) as $ids) {
                $ids = $ids->values()->all();

                $facturas = $this->facturas($ids, [EstadoFactura::Credito->value]);

                // Tope: saldo real de cada cliente
                $saldos = Cliente::withoutGlobalScopes()
                    ->whereIn('id', $ids)
                    ->pluck('saldo_actual', 'id')
                    ->map(fn ($s) => $this->centimos($s))
                    ->all();

                $pendientes = $this->pendientes($facturas, null, $saldos);
                $ultimos = $this->ultimosAbonos($ids);
                                $porFactura = $canal === 'mayorista'
                    ? $this->abonosPorFactura($facturas->pluck('id')->all())
                    : null;

                foreach ($facturas as $f) {
                    $fecha = $this->fechaDe($f);
                    if (($pendientes[$f->id] ?? 0) <= 0 || !$fecha) {
                        continue;
                    }

                                 $vence = $porFactura !== null ? $this->venceConAbonos($fecha, $this->plazoDe($f, $canal), $porFactura[$f->id] ?? []) : $this->venceDe($fecha, $this->plazoDe($f, $canal), $ultimos[$f->cliente_id] ?? null);
                    if (!$hoy->gt($vence)) {
                        continue;
                    }

                    if ($porFactura === null) { $vence = $vence->copy()->subDays($this->plazoDe($f, $canal)); }
                    if (!$res->has($f->cliente_id) || $vence->lt($res->get($f->cliente_id))) {
                        $res->put($f->cliente_id, $vence);
                    }
                }
            }
        }

        return $res->sort();
    }

    // ------------------------------------------------------------------

    private function centimos($valor): int
    {
        return (int) round(((float) $valor) * 100);
    }

    /** cliente_id => fecha del último abono real (los migrados usan `fecha`, los nuevos created_at). */
     /** cliente_id => fecha del último abono real (los migrados usan `fecha`, los nuevos created_at). */
    private function ultimosAbonos(array $clienteIds, ?int $hastaOperacion = null): Collection
    {
        return Abono::whereIn('cliente_id', $clienteIds)
            // Al reimprimir un recibo no cuentan los abonos posteriores a esa visita
            ->when($hastaOperacion, fn ($q) => $q->where(fn ($w) => $w->whereNull('operacion_id')->orWhere('operacion_id', '<=', $hastaOperacion)))
            // Un registro en cero es una visita sin pago, no un abono
            ->where(fn ($w) => $w->where('monto_abono', '<>', 0)->orWhere('efectivo', '<>', 0)->orWhere('sinpe', '<>', 0))
            ->selectRaw('cliente_id, MAX(CASE WHEN operacion_id IS NULL THEN fecha ELSE created_at END) as ultimo')
            ->groupBy('cliente_id')
            ->pluck('ultimo', 'cliente_id');
    }

       /** factura_id => lista ordenada de fechas de los abonos reales de esa factura (para Guana). */
    private function abonosPorFactura(array $facturaIds, ?int $hastaOperacion = null): array
    {
        if (empty($facturaIds)) {
            return [];
        }

        $filas = Abono::whereIn('factura_id', $facturaIds)
            ->when($hastaOperacion, fn ($q) => $q->where(fn ($w) => $w->whereNull('operacion_id')->orWhere('operacion_id', '<=', $hastaOperacion)))
            ->where(fn ($w) => $w->where('monto_abono', '<>', 0)->orWhere('efectivo', '<>', 0)->orWhere('sinpe', '<>', 0))
            ->selectRaw('factura_id, CASE WHEN operacion_id IS NULL THEN fecha ELSE created_at END as f')
            ->get();

        $out = [];
        foreach ($filas as $a) {
            if ($a->f) {
                $out[$a->factura_id][] = Carbon::parse($a->f)->startOfDay();
            }
        }
        foreach ($out as &$lista) {
            usort($lista, fn ($x, $y) => $x->timestamp <=> $y->timestamp);
        }
        unset($lista);

        return $out;
    }

    /**
     * Guana: el abono reinicia el plazo SOLO si llegó antes (o el mismo día) del vencimiento
     * vigente. Un abono a una factura ya vencida no limpia el atraso.
     */
    private function venceConAbonos(Carbon $fecha, int $plazo, array $abonos): Carbon
    {
        $desde = $fecha->copy();

        foreach ($abonos as $dia) {
            if ($dia->lte($desde->copy()->addDays($plazo)) && $dia->gt($desde)) {
                $desde = $dia->copy();
            }
        }

        return $desde->addDays($plazo);
    }

    /** Facturas nuevas, y migradas que tengan saldo_migrado > 0. */
    private function facturas(array $clienteIds, array $estados): Collection
    {
        return Factura::withoutGlobalScopes()
            ->whereIn('cliente_id', $clienteIds)
            ->whereIn('estado', $estados)
            ->where(function ($q) {
                $q->whereNotNull('operacion_id')
                    ->orWhere('saldo_migrado', '>', 0);
            })
            ->with(['operacion' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();
    }

    private function fechaDe(Factura $f): ?Carbon
    {
        // Migrada: solo su fecha real (created_at es la fecha de la migración, no sirve)
        $fecha = $f->operacion_id === null
            ? $f->fecha
            : ($f->fecha ?? $f->operacion?->fecha ?? $f->operacion?->created_at ?? $f->created_at);

        return $fecha ? Carbon::parse($fecha)->startOfDay() : null;
    }

    /**
     * factura_id => pendiente en céntimos.
     * @param  array  $saldos  cliente_id => saldo real en céntimos (tope). Si falta un cliente, no se topa.
     */
    private function pendientes(Collection $facturas, ?int $hastaOperacion, array $saldos = []): array
    {
        if ($facturas->isEmpty()) {
            return [];
        }

        $ids = $facturas->pluck('id');

        // Solo movimientos del sistema nuevo (operacion_id no nulo): los migrados ya están en saldo_migrado
        $sumas = fn (string $modelo, string $col) => $modelo::withoutGlobalScopes()
            ->whereIn('factura_id', $ids)
            ->whereNotNull('operacion_id')
            ->when($hastaOperacion, fn ($q) => $q->where('operacion_id', '<=', $hastaOperacion))
            ->selectRaw("factura_id, SUM($col) as s")->groupBy('factura_id')->pluck('s', 'factura_id');

        $abonado = $sumas(Abono::class, 'monto_abono');
        $devuelto = $sumas(Devolucion::class, 'total');
        $descontado = $sumas(Descuento::class, 'monto');

        $out = [];
        foreach ($facturas as $f) {
            $base = $f->operacion_id === null ? $this->centimos($f->saldo_migrado) : $this->centimos($f->total);
            $out[$f->id] = $base
                - $this->centimos($abonado[$f->id] ?? 0)
                - $this->centimos($devuelto[$f->id] ?? 0)
                - $this->centimos($descontado[$f->id] ?? 0);
        }

        // Tope por cliente: hay abonos del sistema nuevo sin factura_id (o facturas de otra
        // sucursal) que no restan de ninguna factura. Lo pendiente nunca puede superar lo que
        // el cliente realmente debe; el exceso se descuenta de las facturas más viejas primero.
        foreach ($facturas->groupBy('cliente_id') as $clienteId => $grupo) {
            if (!array_key_exists($clienteId, $saldos)) {
                continue;
            }

            $tope = max(0, (int) $saldos[$clienteId]);
            $suma = 0;
            foreach ($grupo as $f) {
                $suma += max(0, $out[$f->id]);
            }

            $exceso = $suma - $tope;
            if ($exceso <= 0) {
                continue;
            }

            $orden = $grupo->all();
            usort($orden, function ($a, $b) {
                $ta = $this->fechaDe($a)?->timestamp ?? PHP_INT_MAX;
                $tb = $this->fechaDe($b)?->timestamp ?? PHP_INT_MAX;

                return [$ta, $a->id] <=> [$tb, $b->id];
            });

            foreach ($orden as $f) {
                if ($exceso <= 0) {
                    break;
                }
                $p = max(0, $out[$f->id]);
                if ($p === 0) {
                    continue;
                }
                $quita = min($p, $exceso);
                $out[$f->id] = $p - $quita;
                $exceso -= $quita;
            }
        }

        return $out;
    }
}