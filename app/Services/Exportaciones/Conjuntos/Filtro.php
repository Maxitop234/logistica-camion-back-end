<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Sector;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Filtro que acepta una tabla de reportes: lo que el panel necesita para
 * dibujarlo y las reglas para validar su valor. La tabla lo aplica a su
 * consulta en {@see ConjuntoTabular::filtrar()}.
 */
final readonly class Filtro
{
    public const SELECCION = 'seleccion';

    public const BOOLEANO = 'booleano';

    public const TEXTO = 'texto';

    /**
     * @param  self::SELECCION|self::BOOLEANO|self::TEXTO  $tipo
     * @param  list<mixed>  $reglas  Reglas de validación del valor.
     * @param  array<int|string, string>|Closure(): array<int|string, string>  $opciones  Valor => etiqueta (solo selección).
     */
    private function __construct(
        public string $clave,
        public string $etiqueta,
        public string $tipo,
        public array $reglas,
        private array|Closure $opciones = [],
    ) {}

    /**
     * Selección entre valores fijos.
     *
     * @param  array<string, string>  $opciones
     */
    public static function seleccion(string $clave, string $etiqueta, array $opciones): self
    {
        return new self($clave, $etiqueta, self::SELECCION, ['string', Rule::in(array_keys($opciones))], $opciones);
    }

    public static function booleano(string $clave, string $etiqueta): self
    {
        return new self($clave, $etiqueta, self::BOOLEANO, ['boolean']);
    }

    /**
     * Búsqueda por texto, sin distinguir mayúsculas.
     */
    public static function texto(string $clave, string $etiqueta): self
    {
        return new self($clave, $etiqueta, self::TEXTO, ['string', 'max:100']);
    }

    /**
     * Por chofer. El nombre está cifrado: se filtra por ID, nunca por texto.
     */
    public static function chofer(): self
    {
        return new self('chofer', 'Chofer', self::SELECCION, ['integer', Rule::exists('choferes', 'id')], static fn (): array => Chofer::query()->get()
            ->sortBy(fn (Chofer $c): string => mb_strtolower((string) $c->nombre_cifrado))
            ->mapWithKeys(fn (Chofer $c): array => [$c->id => (string) $c->nombre_cifrado])
            ->all());
    }

    public static function camion(): self
    {
        return new self('camion', 'Camión', self::SELECCION, ['integer', Rule::exists('camiones', 'id')], static fn (): array => Camion::query()
            ->orderBy('patente')->pluck('patente', 'id')->all());
    }

    public static function sector(): self
    {
        return new self('sector', 'Sector', self::SELECCION, ['integer', Rule::exists('sectores', 'id')], static fn (): array => Sector::query()
            ->orderBy('nombre')->pluck('nombre', 'id')->all());
    }

    /**
     * @return list<array{valor: int|string, etiqueta: string}>
     */
    public function opciones(): array
    {
        $opciones = $this->opciones instanceof Closure ? ($this->opciones)() : $this->opciones;
        $lista = [];
        foreach ($opciones as $valor => $etiqueta) {
            $lista[] = ['valor' => $valor, 'etiqueta' => $etiqueta];
        }

        return $lista;
    }

    /**
     * Valor ya validado, con el tipo que espera la consulta.
     */
    public function normalizar(mixed $valor): string|bool
    {
        return match ($this->tipo) {
            self::BOOLEANO => filter_var($valor, FILTER_VALIDATE_BOOLEAN),
            self::TEXTO => trim((string) $valor),
            default => (string) $valor,
        };
    }

    /**
     * Valor normalizado en palabras: la etiqueta de la opción elegida.
     */
    public function describir(string|bool $valor): string
    {
        if (is_bool($valor)) {
            return $valor ? 'Sí' : 'No';
        }
        if ($this->tipo !== self::SELECCION) {
            return $valor;
        }
        foreach ($this->opciones() as $opcion) {
            if ((string) $opcion['valor'] === $valor) {
                return $opcion['etiqueta'];
            }
        }

        return $valor;
    }

    /**
     * Patrón ILIKE que busca el texto tal cual (sin comodines del usuario).
     */
    public static function patron(string $texto): string
    {
        return '%'.addcslashes($texto, '%_\\').'%';
    }
}
