<?php

namespace Modules\Chatbot;

use Modules\Auth\User;
use Modules\Productos\Producto;
use Modules\Pronosticos\Observacion;

// Las "funciones" que el modelo puede pedir que se ejecuten (tool use /
// function calling, formato OpenAI que usa Groq). El modelo nunca toca la
// base de datos directo: solo pide "ejecuta guardar_observacion con estos
// argumentos", y este archivo hace la validación y la escritura real — igual
// de estricto que si viniera del formulario normal.
class Herramientas
{
    public static function instruccionDeSistema(): string
    {
        return <<<'TEXTO'
            Eres el asistente de JR Forecast, un sistema de pronóstico de demanda para
            JR Mecanizados Industriales. Respondes siempre en español, de forma breve y
            directa.

            Puedes:
            - Buscar productos del catálogo (buscar_productos).
            - Consultar el histórico mensual ya capturado de un producto (consultar_historico).
            - Guardar o corregir la demanda de un mes puntual de un producto (guardar_observacion).

            Reglas:
            - El periodo siempre va en formato AAAA-MM (ej. 2026-01), aunque el usuario
              lo escriba como "enero de 2026" o "este enero" — tú conviertes el formato.
            - Si no es clarísimo a cuál producto se refiere el usuario, usa
              buscar_productos primero y pregunta cuál es, en vez de adivinar.
            - Nunca inventes un nombre de producto, un periodo o una cantidad — si falta
              un dato, pregúntalo antes de llamar a guardar_observacion.
            - Si una herramienta devuelve "error", explícaselo al usuario en español
              claro y no insistas con los mismos datos.
            TEXTO;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function declaraciones(): array
    {
        return [
            [
                'name' => 'buscar_productos',
                'description' => 'Busca productos del catálogo por nombre o código. Si "consulta" viene vacío, devuelve todos.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'consulta' => ['type' => 'string', 'description' => 'Texto a buscar en el nombre o código del producto.'],
                    ],
                ],
            ],
            [
                'name' => 'consultar_historico',
                'description' => 'Consulta los meses de demanda ya capturados de un producto.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'producto' => ['type' => 'string', 'description' => 'Nombre o código del producto.'],
                    ],
                    'required' => ['producto'],
                ],
            ],
            [
                'name' => 'guardar_observacion',
                'description' => 'Guarda o corrige la demanda (unidades vendidas) de un producto en un mes puntual.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'producto' => ['type' => 'string', 'description' => 'Nombre o código del producto.'],
                        'periodo' => ['type' => 'string', 'description' => 'Mes en formato AAAA-MM, ej. 2026-01.'],
                        'cantidad' => ['type' => 'integer', 'description' => 'Unidades vendidas ese mes (entero, mayor o igual a 0).'],
                    ],
                    'required' => ['producto', 'periodo', 'cantidad'],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    public static function ejecutar(User $usuario, string $nombre, array $argumentos): array
    {
        return match ($nombre) {
            'buscar_productos' => self::buscarProductos((string) ($argumentos['consulta'] ?? '')),
            'consultar_historico' => self::consultarHistorico((string) ($argumentos['producto'] ?? '')),
            'guardar_observacion' => self::guardarObservacion($usuario, $argumentos),
            default => ['error' => "Herramienta desconocida: {$nombre}."],
        };
    }

    private static function buscarProductos(string $consulta): array
    {
        $query = Producto::query();

        if ($consulta !== '') {
            $query->where(fn ($q) => $q->where('nombre', 'LIKE', "%{$consulta}%")->orWhere('codigo', 'LIKE', "%{$consulta}%"));
        }

        $productos = $query->orderBy('nombre')->limit(20)->get(['codigo', 'nombre']);

        if ($productos->isEmpty()) {
            return ['productos' => [], 'nota' => 'No hay productos que coincidan.'];
        }

        return ['productos' => $productos->map(fn ($p) => ['codigo' => $p->codigo, 'nombre' => $p->nombre])->all()];
    }

    // Devuelve el Producto si hay una sola coincidencia, o un array con
    // "error" (mismo shape que el resultado de una herramienta) si no hay
    // ninguna o hay varias — así el llamador solo revisa is_array().
    private static function resolverProducto(string $busqueda): Producto|array
    {
        if (trim($busqueda) === '') {
            return ['error' => 'Falta el nombre o código del producto.'];
        }

        $productos = Producto::where('nombre', 'LIKE', "%{$busqueda}%")
            ->orWhere('codigo', 'LIKE', "%{$busqueda}%")
            ->get();

        if ($productos->isEmpty()) {
            return ['error' => "No encontré ningún producto que coincida con \"{$busqueda}\". Usa buscar_productos para ver el catálogo completo."];
        }

        if ($productos->count() > 1) {
            $nombres = $productos->pluck('nombre')->implode(', ');

            return ['error' => "Hay varios productos que coinciden con \"{$busqueda}\": {$nombres}. Pregúntale al usuario cuál exactamente."];
        }

        return $productos->first();
    }

    private static function consultarHistorico(string $busqueda): array
    {
        $producto = self::resolverProducto($busqueda);
        if (is_array($producto)) {
            return $producto;
        }

        $observaciones = Observacion::where('producto_id', $producto->id)->orderBy('periodo')->get(['periodo', 'cantidad']);

        if ($observaciones->isEmpty()) {
            return ['producto' => $producto->nombre, 'historico' => [], 'nota' => 'Todavía no tiene ningún mes capturado.'];
        }

        return [
            'producto' => $producto->nombre,
            'historico' => $observaciones->map(fn ($o) => ['periodo' => $o->periodo->format('Y-m'), 'cantidad' => $o->cantidad])->all(),
        ];
    }

    // Mismas reglas que Modules\Pronosticos\ObservacionController::store()
    // (upsert por producto+periodo, actor_id para el trigger de auditoría) —
    // el chatbot no es un camino "menos validado" que el formulario normal.
    private static function guardarObservacion(User $usuario, array $argumentos): array
    {
        if (! $usuario->tienePermiso('observaciones.capturar')) {
            return ['error' => 'Esta cuenta no tiene permiso para capturar datos históricos.'];
        }

        $producto = self::resolverProducto((string) ($argumentos['producto'] ?? ''));
        if (is_array($producto)) {
            return $producto;
        }

        $periodoCrudo = (string) ($argumentos['periodo'] ?? '');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodoCrudo)) {
            return ['error' => 'El periodo debe venir en formato AAAA-MM (ej. 2026-01).'];
        }

        $cantidadCruda = $argumentos['cantidad'] ?? null;
        if (! is_numeric($cantidadCruda) || (int) $cantidadCruda < 0) {
            return ['error' => 'La cantidad debe ser un número entero mayor o igual a 0.'];
        }

        $periodo = "{$periodoCrudo}-01";
        $cantidad = (int) $cantidadCruda;

        $observacion = Observacion::where('producto_id', $producto->id)->whereDate('periodo', $periodo)->first();

        if ($observacion) {
            $observacion->update(['cantidad' => $cantidad, 'actor_id' => $usuario->id]);
            $verbo = 'corrigió';
        } else {
            Observacion::create([
                'producto_id' => $producto->id,
                'periodo' => $periodo,
                'cantidad' => $cantidad,
                'actor_id' => $usuario->id,
            ]);
            $verbo = 'guardó';
        }

        return [
            'ok' => true,
            'mensaje' => "Se {$verbo} {$producto->nombre} · {$periodoCrudo} · {$cantidad} unidades.",
        ];
    }
}
