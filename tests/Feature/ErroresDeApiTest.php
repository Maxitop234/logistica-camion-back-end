<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

const MENSAJE_GENERAL = 'No pudimos completar la acción. Intenta de nuevo.';

it('no expone la excepción ni la traza aunque la depuración esté activa', function () {
    config(['app.debug' => true]);
    Route::get('api/v1/_falla', fn () => throw new RuntimeException('SQLSTATE[42P01] tabla secreta'));

    $this->getJson('/api/v1/_falla')
        ->assertStatus(500)
        ->assertExactJson(['message' => MENSAJE_GENERAL]);
});

it('no revela el nombre del modelo cuando no existe el registro', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));

    $this->getJson('/api/v1/camiones/999999')
        ->assertNotFound()
        ->assertExactJson(['message' => 'No encontramos lo que buscas.']);
});

it('conserva los mensajes propios de abort', function () {
    Route::get('api/v1/_propio', fn () => abort(409, 'La ruta ya fue finalizada.'));

    $this->getJson('/api/v1/_propio')->assertStatus(409)->assertExactJson(['message' => 'La ruta ya fue finalizada.']);
});

it('responde en español sin sesión y en las validaciones', function () {
    $this->getJson('/api/v1/camiones')
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Tu sesión no es válida. Inicia sesión de nuevo.');

    $this->postJson('/api/v1/auth/login', [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'El campo correo es obligatorio.');
});
