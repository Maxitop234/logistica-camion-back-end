<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El arriendo pasa a ser monto + periodo (día, semana o mes). Es aditiva:
     * lo existente queda con periodo «dia» y el mismo monto; las columnas
     * `costo_arriendo_diario` y `costo_diario` se conservan sin uso.
     */
    public function up(): void
    {
        Schema::table('camiones', function (Blueprint $table) {
            $table->unsignedInteger('arriendo_monto')->nullable();
            $table->string('arriendo_periodo', 10)->default('dia');
        });
        Schema::table('camion_arriendos', function (Blueprint $table) {
            $table->unsignedInteger('monto')->nullable();
            $table->string('periodo', 10)->default('dia');
        });

        DB::statement('update camiones set arriendo_monto = costo_arriendo_diario');
        DB::statement('update camion_arriendos set monto = costo_diario');
    }

    public function down(): void
    {
        Schema::table('camion_arriendos', function (Blueprint $table) {
            $table->dropColumn(['monto', 'periodo']);
        });
        Schema::table('camiones', function (Blueprint $table) {
            $table->dropColumn(['arriendo_monto', 'arriendo_periodo']);
        });
    }
};
