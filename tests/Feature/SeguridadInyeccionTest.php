<?php

use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Sector;
use App\Models\User;
use App\Support\CeldaSegura;
use Laravel\Sanctum\Sanctum;

function comoAdmin(): User
{
    $admin = User::factory()->create(['role' => 'administrador']);
    Sanctum::actingAs($admin);

    return $admin;
}

it('trata como texto o rechaza los intentos de inyección SQL', function (string $ataque) {
    comoAdmin();
    Camion::factory()->create();

    $this->getJson('/api/v1/puntos?sector_id='.urlencode($ataque))->assertUnprocessable();
    $this->getJson('/api/v1/puntos?estado_llenado='.urlencode($ataque))->assertUnprocessable();
    $this->getJson('/api/v1/rutas?chofer_id='.urlencode($ataque))->assertUnprocessable();
    $this->getJson('/api/v1/camiones/'.rawurlencode($ataque))->assertNotFound();
    $this->postJson('/api/v1/auth/login', ['email' => $ataque, 'password' => $ataque, 'device_name' => 'x'])->assertUnprocessable();

    expect(Camion::count())->toBe(1)->and(User::count())->toBe(1);
})->with(["1' OR '1'='1", '1; DROP TABLE camiones;--', '1 UNION SELECT password FROM users']);

it('guarda el texto con comillas o HTML sin interpretarlo', function () {
    comoAdmin();
    $nombre = "<script>alert(1)</script> '); DROP TABLE sectores;--";

    $this->postJson('/api/v1/sectores', ['nombre' => $nombre, 'dias_recoleccion' => [1], 'periodicidad_semanal' => 1])
        ->assertCreated()
        ->assertJsonPath('data.nombre', $nombre);

    expect(Sector::where('nombre', $nombre)->count())->toBe(1);
});

it('ignora campos que no se pueden asignar en masa', function () {
    comoAdmin();
    $camion = Camion::factory()->create();
    $chofer = Chofer::factory()->create();

    $this->putJson("/api/v1/camiones/{$camion->id}", ['marca' => 'Hino', 'desactivado_por_user_id' => 999, 'id' => 999])->assertOk();
    $this->putJson("/api/v1/choferes/{$chofer->id}", ['nombre' => 'Otro', 'role' => 'administrador', 'user_id' => 1])->assertOk();

    expect($camion->fresh())->id->toBe($camion->id)
        ->desactivado_por_user_id->toBeNull()
        ->and($chofer->fresh()->user->role)->toBe('chofer')
        ->and($chofer->fresh()->user_id)->toBe($chofer->user_id);
});

it('neutraliza las fórmulas en las celdas exportadas', function (string $entrada, string $esperado) {
    expect(CeldaSegura::texto($entrada))->toBe($esperado);
})->with([
    ['=HYPERLINK("http://x")', '\'=HYPERLINK("http://x")'],
    ['+1+cmd|calc', "'+1+cmd|calc"],
    ['-2+3', "'-2+3"],
    ['@SUM(A1)', "'@SUM(A1)"],
    ["\t=1", "'\t=1"],
    ['-5,0 %', '-5,0 %'],
    ['-38.7', '-38.7'],
    ['Av. Alemania 123', 'Av. Alemania 123'],
]);

it('limita los intentos de login desde una misma IP aunque cambie el correo', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->postJson('/api/v1/auth/login', ['email' => "u{$i}@example.com", 'password' => 'mala-clave-123', 'device_name' => 'x'])->assertUnauthorized();
    }

    $this->postJson('/api/v1/auth/login', ['email' => 'otro@example.com', 'password' => 'mala-clave-123', 'device_name' => 'x'])->assertTooManyRequests();
});

it('responde con cabeceras de seguridad y CORS solo para orígenes permitidos', function () {
    config(['cors.allowed_origins' => ['https://panel.example.com']]);

    $this->getJson('/api/v1/auth/opciones', ['Origin' => 'https://panel.example.com'])
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Access-Control-Allow-Origin', 'https://panel.example.com');

    $permitido = $this->getJson('/api/v1/auth/opciones', ['Origin' => 'https://malo.example.com'])->headers->get('Access-Control-Allow-Origin');
    expect($permitido)->not->toBe('https://malo.example.com')->not->toBe('*');
});
