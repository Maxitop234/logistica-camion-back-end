<?php

use App\Models\Chofer;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Storage::fake('local');
    $this->chofer = Chofer::factory()->sinLicencia()->create([
        'licencia_clase' => null,
        'licencia_archivo_path' => 'licencias/hoja.pdf',
    ]);
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
});

it('exige elegir una clase válida al verificar', function (array $datos) {
    $this->postJson("/api/v1/choferes/{$this->chofer->id}/licencia/verificar", $datos)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('licencia_clase');

    expect($this->chofer->fresh()->licencia_estado)->not->toBe(Chofer::LICENCIA_VERIFICADA);
})->with([[[]], [['licencia_clase' => 'Z9']]]);

it('guarda la clase elegida al verificar', function () {
    $this->postJson("/api/v1/choferes/{$this->chofer->id}/licencia/verificar", ['licencia_clase' => 'A5'])
        ->assertOk()
        ->assertJsonPath('data.licencia_clase', 'A5');
});
