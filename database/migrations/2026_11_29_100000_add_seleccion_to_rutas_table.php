<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Criterio de selección de las rutas que eligen sus puntos al conocerse el GPS
 * del chofer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rutas', function (Blueprint $table) {
            $table->string('seleccion_criterio', 20)->nullable();
            $table->unsignedSmallInteger('seleccion_cantidad')->nullable();
            $table->boolean('seleccion_priorizar_lleno')->nullable();
            // Momento en que ya se buscaron los puntos y aviso si faltaron.
            $table->timestampTz('seleccion_intentada_en')->nullable();
            $table->string('aviso_seleccion', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rutas', function (Blueprint $table) {
            $table->dropColumn([
                'seleccion_criterio', 'seleccion_cantidad', 'seleccion_priorizar_lleno',
                'seleccion_intentada_en', 'aviso_seleccion',
            ]);
        });
    }
};
