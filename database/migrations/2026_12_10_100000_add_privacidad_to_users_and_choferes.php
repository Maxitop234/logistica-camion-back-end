<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ley 21.719: acuse del aviso de privacidad por usuario y marca de
 * anonimización (supresión) del chofer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('aviso_privacidad_version', 32)->nullable()->after('password_cambiada_en');
            $table->timestampTz('aviso_privacidad_acusado_en')->nullable()->after('aviso_privacidad_version');
        });

        Schema::table('choferes', function (Blueprint $table) {
            $table->timestampTz('anonimizado_en')->nullable()->after('avatar_config');
        });
    }

    public function down(): void
    {
        Schema::table('choferes', function (Blueprint $table) {
            $table->dropColumn('anonimizado_en');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['aviso_privacidad_version', 'aviso_privacidad_acusado_en']);
        });
    }
};
