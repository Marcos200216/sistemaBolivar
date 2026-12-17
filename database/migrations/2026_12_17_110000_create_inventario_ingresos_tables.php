<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventario_ingresos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('estado', 15)->default('abierto'); // abierto, finalizado, cancelado
            $table->unsignedInteger('total_unidades')->default(0);
            $table->timestamp('abierto_at')->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->timestamps();

            $table->index('estado');
        });

        Schema::create('inventario_ingreso_lineas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ingreso_id');
            $table->unsignedBigInteger('subcategoria_id');
            $table->string('tipo', 150);
            $table->string('categoria', 150);
            $table->string('talla', 30);
            $table->unsignedInteger('cantidad');
            $table->unsignedBigInteger('variante_id')->nullable();
            $table->unsignedInteger('stock_despues')->nullable();
            $table->timestamps();

            $table->unique(['ingreso_id', 'subcategoria_id', 'talla'], 'ingreso_lineas_unica');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_ingreso_lineas');
        Schema::dropIfExists('inventario_ingresos');
    }
};