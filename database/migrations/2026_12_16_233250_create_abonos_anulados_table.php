<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('abonos_anulados', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->unsignedBigInteger('operacion_id')->index();
            $table->unsignedBigInteger('cliente_id')->index();
            $table->unsignedBigInteger('anulado_por')->nullable();
            $table->decimal('monto_total', 12, 2);
            $table->decimal('saldo_cliente_antes', 12, 2);
            $table->decimal('saldo_cliente_despues', 12, 2);
            $table->string('motivo', 500);
            $table->json('filas');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abonos_anulados');
    }
};