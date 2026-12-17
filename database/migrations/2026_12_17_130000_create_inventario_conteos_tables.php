<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventario_conteos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('estado', 20)->default('abierto')->index();
            $table->unsignedInteger('total_faltantes')->default(0);
            $table->unsignedInteger('total_sobrantes')->default(0);
            $table->timestamp('abierto_at')->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->timestamps();
        });

        Schema::create('inventario_conteo_lineas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conteo_id');
            $table->unsignedBigInteger('subcategoria_id');
            $table->string('tipo', 150);
            $table->string('categoria', 150);
            $table->string('talla', 30);
            $table->integer('stock_esperado')->nullable();
            $table->unsignedInteger('cantidad_contada')->nullable();
            $table->integer('diferencia')->nullable();
            $table->integer('stock_despues')->nullable();
            $table->timestamps();

            $table->unique(['conteo_id', 'subcategoria_id', 'talla'], 'conteo_lineas_unica');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_conteo_lineas');
        Schema::dropIfExists('inventario_conteos');
    }
};