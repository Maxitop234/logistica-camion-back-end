<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Filas importadas sin coordenadas: no son puntos hasta que el administrador
     * las ubica en el mapa, así ningún punto queda sin ubicación.
     */
    public function up(): void
    {
        Schema::create('puntos_por_ubicar', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('direccion')->nullable();
            $table->foreignId('sector_id')->nullable()->constrained('sectores')->nullOnDelete();
            $table->string('tipo_punto', 32)->default('calle');
            $table->string('tipo_material', 16)->nullable();
            $table->text('nota')->nullable();
            $table->text('url')->nullable();
            $table->string('codigo_externo', 64)->unique();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('puntos_por_ubicar');
    }
};
