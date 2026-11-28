<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cargas_combustible', function (Blueprint $table) {
            $table->id();
            $table->uuid('sync_uuid')->unique();
            $table->foreignId('chofer_id')->constrained('choferes')->cascadeOnDelete();
            $table->foreignId('camion_id')->constrained('camiones')->cascadeOnDelete();
            $table->foreignId('ruta_id')->nullable()->constrained('rutas')->nullOnDelete();
            $table->string('tipo', 20);
            $table->decimal('precio_litro', 8, 2);
            $table->unsignedInteger('monto');
            $table->decimal('litros', 9, 3);
            $table->timestampTz('cargada_en');
            $table->timestampsTz();
            $table->index(['camion_id', 'cargada_en']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cargas_combustible');
    }
};
