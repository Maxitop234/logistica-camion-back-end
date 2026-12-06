<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un punto sin medición entra a la ruta por calendario (ADR-0013): su
     * estado inicial es desconocido (null), no «vacío», y no tiene origen de
     * dato hasta que alguien o algo lo mida.
     */
    public function up(): void
    {
        Schema::table('ruta_puntos', function (Blueprint $table) {
            $table->string('estado_llenado_inicial', 16)->nullable()->change();
        });
        Schema::table('puntos', function (Blueprint $table) {
            $table->string('origen_actualizacion', 24)->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('puntos')->whereNull('origen_actualizacion')->update(['origen_actualizacion' => 'manual']);
        Schema::table('puntos', function (Blueprint $table) {
            $table->string('origen_actualizacion', 24)->nullable(false)->default('manual')->change();
        });
        DB::table('ruta_puntos')->whereNull('estado_llenado_inicial')->update(['estado_llenado_inicial' => 'vacio']);
        Schema::table('ruta_puntos', function (Blueprint $table) {
            $table->string('estado_llenado_inicial', 16)->nullable(false)->change();
        });
    }
};
