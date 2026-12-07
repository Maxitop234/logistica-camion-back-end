<?php

use App\Models\Administrador;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * `users.name` de los administradores guardaba el nombre real en texto
     * plano; pasa a un valor genérico (el nombre real queda cifrado en
     * `administradores.nombre_completo`).
     */
    public function up(): void
    {
        DB::table('users')
            ->where('role', 'administrador')
            ->update(['name' => User::NOMBRE_GENERICO_ADMIN]);
    }

    /**
     * Restaura el nombre desde el perfil cifrado.
     */
    public function down(): void
    {
        Administrador::query()->with('user')->each(function (Administrador $admin): void {
            $admin->user?->forceFill(['name' => $admin->nombre_completo])->save();
        });
    }
};
