<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marca de camión arrendado y su historial por fechas de vigencia, para que
     * un cambio de hoy no altere los KPI de períodos anteriores.
     */
    public function up(): void
    {
        Schema::table('camiones', function (Blueprint $table) {
            $table->boolean('arrendado')->default(true);
        });

        Schema::create('camion_arriendos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('camion_id')->constrained('camiones')->cascadeOnDelete();
            $table->boolean('arrendado');
            $table->unsignedInteger('costo_diario')->nullable();
            // null = desde siempre / vigente hasta hoy. Ambas fechas son inclusivas.
            $table->date('vigente_desde')->nullable();
            $table->date('vigente_hasta')->nullable();
            $table->timestampsTz();
            $table->unique(['camion_id', 'vigente_desde']);
        });

        // Los camiones existentes conservan su valor actual para todo el pasado.
        DB::statement(
            'insert into camion_arriendos (camion_id, arrendado, costo_diario, created_at, updated_at)
             select id, arrendado, costo_arriendo_diario, now(), now() from camiones'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('camion_arriendos');
        Schema::table('camiones', function (Blueprint $table) {
            $table->dropColumn('arrendado');
        });
    }
};
