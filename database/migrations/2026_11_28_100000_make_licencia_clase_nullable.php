<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * La clase de licencia puede quedar pendiente (null) hasta que se conozca.
     */
    public function up(): void
    {
        Schema::table('choferes', function (Blueprint $table) {
            $table->string('licencia_clase')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('choferes', function (Blueprint $table) {
            $table->string('licencia_clase')->nullable()->default('A4')->change();
        });
    }
};
