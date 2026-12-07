<?php

use App\Models\Chofer;
use App\Models\LicenciaArchivo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    /**
     * Los PDF de licencias pasan del disco (efímero en Render) a la base de
     * datos, cifrados. Lo que exista en el disco se copia; la ruta de
     * `choferes.licencia_archivo_path` queda como identificador opaco.
     */
    public function up(): void
    {
        Schema::create('licencias_archivos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chofer_id')->unique()->constrained('choferes')->cascadeOnDelete();
            $table->text('contenido');
            $table->timestampsTz();
        });

        $disco = Storage::disk('local');
        Chofer::query()->whereNotNull('licencia_archivo_path')->each(function (Chofer $chofer) use ($disco): void {
            $ruta = (string) $chofer->licencia_archivo_path;
            if ($ruta === '' || ! $disco->exists($ruta)) {
                return;
            }
            LicenciaArchivo::updateOrCreate(
                ['chofer_id' => $chofer->id],
                ['contenido' => (string) $disco->get($ruta)],
            );
            $disco->delete($ruta);
        });
    }

    /**
     * Devuelve los PDF al disco en la ruta registrada y elimina la tabla.
     */
    public function down(): void
    {
        $disco = Storage::disk('local');
        LicenciaArchivo::query()->with('chofer')->each(function (LicenciaArchivo $archivo) use ($disco): void {
            $ruta = $archivo->chofer?->licencia_archivo_path;
            if (is_string($ruta) && $ruta !== '') {
                $disco->put($ruta, $archivo->contenido);
            }
        });

        Schema::dropIfExists('licencias_archivos');
    }
};
