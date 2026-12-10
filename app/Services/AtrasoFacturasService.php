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
 * Atraso por FALTA DE ABONO. Solo facturas hechas en el sistema nuevo (operacion_id no nulo)
 * que todavía tienen saldo.
 * El plazo se cuenta desde lo más reciente entre la fecha de la factura y el último abono
 * del cliente (cualquier abono con monto reinicia el conteo).
 *  - Guana (mayorista): `plazo` de la factura (15/30/45; si es 0, 30).
 *  - Azur: siempre 30 días.
 *
 * vencidas():    estado al momento de una visita (para el recibo; no cambia al reimprimir).
 * referencias(): estado de HOY por cliente (Rutas, Dashboard, Reportes).
 * No depende del Global Scope: funciona igual en tinker.
 */
class AtrasoFacturasService
{
    public const PLAZO_AZUR = 30;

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

    /** Recibo: facturas atrasadas al momento de $operacion. */
    public function vencidas(Operacion $operacion, Cliente $cliente, string $canal): array
    {
        $referencia = Carbon::parse($operacion->fecha ?? $operacion->created_at)->startOfDay();

        $facturas = $this->facturasNuevas([$cliente->id], [EstadoFactura::Credito->value, EstadoFactura::Saldada->value])
            ->where('operacion_id', '<=', $operacion->id);

        $pendientes = $this->pendientes($facturas, $operacion->id);
        $ultimoAbono = $this->ultimosAbonos([$cliente->id], $operacion->id)[$cliente->id] ?? null;

        $filas = [];
        foreach ($facturas as $f) {
            $pendiente = $pendientes[$f->id] ?? 0;
            $fecha = $this->fechaDe($f);
            if ($pendiente <= 0 || !$fecha) {
                continue;
            }

            $plazo = $this->plazoDe($f, $canal);
            $vence = $this->venceDe($fecha, $ultimoAbono, $plazo);

            if ($referencia->lte($vence)) {
                continue; // todavía no vence
            }

            $filas[] = [
                'numero' => $f->operacion?->numero,
                'fecha' => $fecha->format('d/m/Y'),
                'vence' => $vence->format('d/m/Y'),
                'plazo' => $plazo,
                'pendiente' => round($pendiente / 100, 2),
                'dias' => (int) $vence->diffInDays($referencia),
            ];
        }

        usort($filas, fn ($a, $b) => $b['dias'] <=> $a['dias']);

        return $filas;
    }

    /**
     * Hoy: clientes con al menos una factura nueva atrasada y con saldo.
     * @param  Collection  $clientes  objetos con id (y sucursal_id; si falta, se usa la de la sesión)
     * @return Collection  cliente_id => Carbon (su vencimiento más viejo),
     *                     del más antiguo al más reciente. Los días de atraso = ese Carbon hasta hoy.
     */
    public function referencias(Collection $clientes): Collection
    {
        $hoy = now()->startOfDay();
        $res = collect();

        foreach ($clientes->groupBy(fn ($c) => $c->sucursal_id ?? session('sucursal_id')) as $sucursalId => $grupo) {
            $canal = $this->canalDeSucursal($sucursalId ? (int) $sucursalId : null);

            foreach ($grupo->pluck('id')->unique()->chunk(500) as $ids) {
                $facturas = $this->facturasNuevas($ids->all(), [EstadoFactura::Credito->value]);
                $pendientes = $this->pendientes($facturas, null);
                $abonos = $this->ultimosAbonos($ids->all(), null);

                foreach ($facturas as $f) {
                    $fecha = $this->fechaDe($f);
                    if (($pendientes[$f->id] ?? 0) <= 0 || !$fecha) {
                        continue;
                    }

                    $vence = $this->venceDe($fecha, $abonos[$f->cliente_id] ?? null, $this->plazoDe($f, $canal));
                    if (!$hoy->gt($vence)) {
                        continue;
                    }

                    if (!isset($res[$f->cliente_id]) || $vence->lt($res[$f->cliente_id])) {
                        $res[$f->cliente_id] = $vence;
                    }
                }
            }
        }

        return $res->sort();
    }

    // ------------------------------------------------------------------

    private function venceDe(Carbon $fechaFactura, ?Carbon $ultimoAbono, int $plazo): Carbon
    {
        $desde = $ultimoAbono && $ultimoAbono->gt($fechaFactura) ? $ultimoAbono : $fechaFactura;

        return $desde->copy()->addDays($plazo);
    }

    /** cliente_id => fecha de su último abono con monto. */
    private function ultimosAbonos(array $clienteIds, ?int $hastaOperacion): array
    {
        return Abono::withoutGlobalScopes()
            ->whereIn('cliente_id', $clienteIds)
            ->where('monto_abono', '>', 0)
            ->when($hastaOperacion, fn ($q) => $q->where(
                fn ($w) => $w->whereNull('operacion_id')->orWhere('operacion_id', '<=', $hastaOperacion)
            ))
            ->selectRaw('cliente_id, MAX(COALESCE(fecha, created_at)) as ultimo')
            ->groupBy('cliente_id')
            ->pluck('ultimo', 'cliente_id')
            ->map(fn ($v) => Carbon::parse($v)->startOfDay())
            ->all();
    }

    private function facturasNuevas(array $clienteIds, array $estados): Collection
    {
        return Factura::withoutGlobalScopes()
            ->whereIn('cliente_id', $clienteIds)
            ->whereIn('estado', $estados)
            ->whereNotNull('operacion_id')
            ->with(['operacion' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();
    }

    private function fechaDe(Factura $f): ?Carbon
    {
        $fecha = $f->fecha ?? $f->operacion?->fecha ?? $f->operacion?->created_at ?? $f->created_at;

        return $fecha ? Carbon::parse($fecha)->startOfDay() : null;
    }

    /** factura_id => pendiente en céntimos (total − abonos − devoluciones − descuentos). */
    private function pendientes(Collection $facturas, ?int $hastaOperacion): array
    {
        if ($facturas->isEmpty()) {
            return [];
        }

        $c = fn ($v) => (int) round(((float) $v) * 100);
        $ids = $facturas->pluck('id');

        $sumas = fn (string $modelo, string $col) => $modelo::withoutGlobalScopes()
            ->whereIn('factura_id', $ids)
            ->when($hastaOperacion, fn ($q) => $q->where('operacion_id', '<=', $hastaOperacion))
            ->selectRaw("factura_id, SUM($col) as s")->groupBy('factura_id')->pluck('s', 'factura_id');

        $abonado = $sumas(Abono::class, 'monto_abono');
        $devuelto = $sumas(Devolucion::class, 'total');
        $descontado = $sumas(Descuento::class, 'monto');

        $out = [];
        foreach ($facturas as $f) {
            $out[$f->id] = $c($f->total) - $c($abonado[$f->id] ?? 0) - $c($devuelto[$f->id] ?? 0) - $c($descontado[$f->id] ?? 0);
        }

        return $out;
    }
}