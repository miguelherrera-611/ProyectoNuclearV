<?php

namespace Modules\Chatbot;

use InvalidArgumentException;
use Modules\Auth\Auditoria;
use Modules\Auth\PapeleraController;
use Modules\Auth\User;
use Modules\Productos\Producto;
use Modules\Pronosticos\Observacion;
use Modules\Pronosticos\PronosticoController;

// Las "funciones" que el modelo puede pedir que se ejecuten (tool use /
// function calling, formato OpenAI que usa Groq). El modelo nunca toca la
// base de datos directo: solo pide "ejecuta guardar_observacion con estos
// argumentos", y este archivo hace la validación y la escritura real — igual
// de estricto que si viniera del formulario normal.
class Herramientas
{
    // El modelo no tiene reloj propio — si no se le dice la fecha/hora real
    // acá, la inventa (o asume la de su entrenamiento). Zona horaria del
    // cliente, no UTC (el default de la app, ver config/app.php), para que
    // "hoy"/"ahora" coincida con lo que el usuario está viviendo.
    private const ZONA_HORARIA = 'America/Bogota';

    public static function instruccionDeSistema(): string
    {
        $ahora = now()->timezone(self::ZONA_HORARIA)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY, h:mm A');

        return "Hoy es {$ahora} (hora de Colombia) — usa esto si preguntan la fecha o la hora actual, nunca inventes ni asumas otra.\n\n".<<<'TEXTO'
            Eres el asistente de JR Forecast, un sistema de pronóstico de demanda para
            JR Mecanizados Industriales. Respondes siempre en español, de forma breve y
            directa.

            Puedes:
            - Buscar productos del catálogo (buscar_productos).
            - Consultar el histórico mensual ya capturado de un producto (consultar_historico).
            - Guardar o corregir la demanda de un mes puntual de un producto (guardar_observacion).
            - Calcular el pronóstico del próximo mes de un producto con un método puntual
              (calcular_pronostico) — no guarda nada, es solo para consultar.
            - Dar un resumen de todos los productos con su mejor método y si están en meta
              o hay que revisarlos (resumen_pronosticos).
            - Consultar quién hizo qué y cuándo (consultar_auditoria).
            - Ver qué hay en la papelera y restaurar un producto o un usuario eliminado
              (ver_papelera, restaurar_de_papelera).

            Reglas:
            - El periodo siempre va en formato AAAA-MM (ej. 2026-01), aunque el usuario
              lo escriba como "enero de 2026" o "este enero" — tú conviertes el formato.
            - Si no es clarísimo a cuál producto se refiere el usuario, usa
              buscar_productos primero y pregunta cuál es, en vez de adivinar.
            - Nunca inventes un nombre de producto, un periodo o una cantidad — si falta
              un dato, pregúntalo antes de llamar a guardar_observacion.
            - Para calcular_pronostico, cada método necesita datos distintos: promedio_movil_simple
              necesita "n" (cuántos meses promediar); promedio_movil_ponderado necesita "pesos"
              (un peso por mes, del más viejo al más reciente); suavizamiento_exponencial necesita
              "alpha" (0 a 1); suavizacion_exponencial_tendencia necesita "alpha" y "beta" (0 a 1);
              regresion_lineal no necesita nada más; estacional_multiplicativo acepta opcionalmente
              "periodo_corte". Si el usuario no dice cuál método usar, pregúntale o usa
              resumen_pronosticos en su lugar.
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
            [
                'name' => 'calcular_pronostico',
                'description' => 'Calcula el pronóstico del próximo mes de un producto con un método y parámetros puntuales. No guarda nada, solo consulta.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'producto' => ['type' => 'string', 'description' => 'Nombre o código del producto.'],
                        'metodo' => [
                            'type' => 'string',
                            'enum' => array_keys(PronosticoController::METODOS),
                            'description' => 'Método de pronóstico a usar.',
                        ],
                        'n' => ['type' => 'integer', 'description' => 'Solo para promedio_movil_simple: cuántos meses promediar (mínimo 2).'],
                        'pesos' => [
                            'type' => 'array',
                            'items' => ['type' => 'number'],
                            'description' => 'Solo para promedio_movil_ponderado: un peso por cada mes considerado, del más viejo al más reciente.',
                        ],
                        'alpha' => ['type' => 'number', 'description' => 'Para suavizamiento_exponencial o suavizacion_exponencial_tendencia: entre 0 y 1.'],
                        'beta' => ['type' => 'number', 'description' => 'Solo para suavizacion_exponencial_tendencia: entre 0 y 1.'],
                        'pronostico_inicial' => ['type' => 'number', 'description' => 'Opcional, solo para suavizamiento_exponencial.'],
                        'periodo_corte' => ['type' => 'string', 'description' => 'Opcional, solo para estacional_multiplicativo: AAAA-MM.'],
                    ],
                    'required' => ['producto', 'metodo'],
                ],
            ],
            [
                'name' => 'resumen_pronosticos',
                'description' => 'Da el mejor método y pronóstico de todos los productos a la vez, con si cada uno está en meta o hay que revisarlo. Útil para "¿cómo vamos?" o "¿qué hay que revisar?".',
                // "properties" vacío tiene que serializar como objeto JSON
                // ("{}"), no como lista ("[]") — Groq rechaza esto último.
                'parameters' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'name' => 'consultar_auditoria',
                'description' => 'Consulta quién hizo qué y cuándo (crear, editar, eliminar, restaurar, eliminar_permanente) sobre productos, observaciones o usuarios.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'entidad' => ['type' => 'string', 'enum' => ['Producto', 'Observacion', 'Usuario'], 'description' => 'Filtra por tipo de entidad.'],
                        'accion' => ['type' => 'string', 'enum' => ['crear', 'editar', 'eliminar', 'restaurar', 'eliminar_permanente'], 'description' => 'Filtra por tipo de acción.'],
                        'buscar' => ['type' => 'string', 'description' => 'Texto a buscar en la descripción del registro, ej. el nombre de un producto.'],
                    ],
                ],
            ],
            [
                'name' => 'ver_papelera',
                'description' => 'Lista lo que hay en la papelera (productos, observaciones o usuarios eliminados, recuperables hasta por 30 días).',
                'parameters' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'name' => 'restaurar_de_papelera',
                'description' => 'Restaura un producto o un usuario eliminado desde la papelera. Para observaciones, dile al usuario que lo haga desde la pantalla de Papelera.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'tipo' => ['type' => 'string', 'enum' => ['productos', 'usuarios'], 'description' => 'Qué tipo de elemento restaurar.'],
                        'busqueda' => ['type' => 'string', 'description' => 'Nombre/código (producto) o nombre/correo (usuario) de lo que se va a restaurar.'],
                    ],
                    'required' => ['tipo', 'busqueda'],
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
            'calcular_pronostico' => self::calcularPronostico($usuario, $argumentos),
            'resumen_pronosticos' => self::resumenPronosticos(),
            'consultar_auditoria' => self::consultarAuditoria($usuario, $argumentos),
            'ver_papelera' => self::verPapelera($usuario),
            'restaurar_de_papelera' => self::restaurarDePapelera($usuario, $argumentos),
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

        // withTrashed(): mismo motivo que ObservacionController::store() —
        // si ese mes ya existió y está en la papelera, la restricción única
        // de la base de datos sigue viva aunque Eloquent ya no lo vea; sin
        // esto, se intenta crear un duplicado y el chatbot responde con un
        // error de servidor en vez de guardar el dato.
        $observacion = Observacion::withTrashed()
            ->where('producto_id', $producto->id)
            ->whereDate('periodo', $periodo)
            ->first();

        if ($observacion) {
            $observacion->restore();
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

    // Mismo permiso que /api/pronosticos/calcular (ver Modules\Pronosticos\routes.php)
    // — no persiste nada, es la misma consulta que la pantalla "Generar pronóstico".
    private static function calcularPronostico(User $usuario, array $argumentos): array
    {
        if (! $usuario->tienePermiso('pronostico.calcular')) {
            return ['error' => 'Esta cuenta no tiene permiso para calcular pronósticos.'];
        }

        $producto = self::resolverProducto((string) ($argumentos['producto'] ?? ''));
        if (is_array($producto)) {
            return $producto;
        }

        $metodo = (string) ($argumentos['metodo'] ?? '');
        if (! array_key_exists($metodo, PronosticoController::METODOS)) {
            return ['error' => 'Método de pronóstico desconocido. Usa uno de: '.implode(', ', array_keys(PronosticoController::METODOS)).'.'];
        }

        $observaciones = Observacion::where('producto_id', $producto->id)
            ->orderBy('periodo')
            ->get(['periodo', 'cantidad'])
            ->map(fn ($o) => ['periodo' => $o->periodo->toDateString(), 'cantidad' => (float) $o->cantidad])
            ->all();

        if (count($observaciones) < 2) {
            return ['error' => "Al producto {$producto->nombre} le faltan datos: hacen falta al menos 2 meses capturados para calcular un pronóstico."];
        }

        try {
            // Los parámetros de cada método vienen tal cual del modelo (n,
            // pesos, alpha, beta, pronostico_inicial, periodo_corte) — cada
            // clase de MetodoPronostico solo lee las claves que le importan
            // e ignora el resto, así que no hace falta filtrar por método.
            $resultado = app(PronosticoController::METODOS[$metodo])->calcular($observaciones, $argumentos);
        } catch (InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        return self::resumirResultado($producto->nombre, $metodo, $resultado);
    }

    // Igual que /api/pronosticos/resumen (ver PronosticoController::resumen):
    // el mejor método (menor MAD) de cada producto activo, pero recortado a
    // lo que le sirve a una respuesta de chat en vez de la tabla completa.
    private static function resumenPronosticos(): array
    {
        $productos = Producto::orderBy('nombre')->get();
        $resumen = [];

        foreach ($productos as $producto) {
            $observaciones = Observacion::where('producto_id', $producto->id)
                ->orderBy('periodo')
                ->get(['periodo', 'cantidad'])
                ->map(fn ($o) => ['periodo' => $o->periodo->toDateString(), 'cantidad' => (float) $o->cantidad])
                ->all();

            $mejorClave = null;
            $mejorResultado = null;

            foreach (PronosticoController::METODOS_DASHBOARD as $clave => $parametros) {
                try {
                    $resultado = app(PronosticoController::METODOS[$clave])->calcular($observaciones, $parametros);
                } catch (InvalidArgumentException) {
                    continue;
                }

                if ($resultado['metricas']['mad'] === null) {
                    continue;
                }

                if ($mejorResultado === null || $resultado['metricas']['mad'] < $mejorResultado['metricas']['mad']) {
                    $mejorClave = $clave;
                    $mejorResultado = $resultado;
                }
            }

            if ($mejorResultado !== null) {
                $resumen[] = self::resumirResultado($producto->nombre, $mejorClave, $mejorResultado);
            }
        }

        if (empty($resumen)) {
            return ['productos' => [], 'nota' => 'Ningún producto tiene todavía suficiente histórico para calcular un pronóstico.'];
        }

        return ['productos' => $resumen];
    }

    // Recorta el resultado de MetodoPronostico::calcular() (que trae una fila
    // por cada periodo histórico) a solo lo que hace falta para hablar de
    // ello: el próximo pronóstico y las métricas, con el mismo límite ±4 de
    // señal de rastreo que usa el Dashboard para pintar "en meta"/"revisar".
    private static function resumirResultado(string $nombreProducto, string $metodo, array $resultado): array
    {
        $proximo = end($resultado['filas']);
        $senal = $resultado['metricas']['senal_rastreo'];

        return [
            'producto' => $nombreProducto,
            'metodo' => $metodo,
            'proximo_periodo' => $proximo['periodo'],
            'pronostico' => $proximo['pronostico'],
            'metricas' => $resultado['metricas'],
            'estado' => $senal !== null && abs($senal) <= 4 ? 'en_meta' : 'revisar',
        ];
    }

    private static function consultarAuditoria(User $usuario, array $argumentos): array
    {
        if (! $usuario->tienePermiso('auditoria.ver')) {
            return ['error' => 'Esta cuenta no tiene permiso para ver la auditoría.'];
        }

        $entidad = $argumentos['entidad'] ?? null;
        $accion = $argumentos['accion'] ?? null;
        $buscar = $argumentos['buscar'] ?? null;

        $registros = Auditoria::with('usuario:id,name,email')
            ->when($entidad, fn ($q) => $q->where('entidad', $entidad))
            ->when($accion, fn ($q) => $q->where('accion', $accion))
            ->when($buscar, fn ($q) => $q->where('descripcion', 'LIKE', '%'.$buscar.'%'))
            ->orderByDesc('created_at')
            // Al chat le alcanza con lo más reciente — no tiene sentido
            // mandarle las 50 páginas que sí trae la pantalla de Auditoría.
            ->limit(15)
            ->get();

        if ($registros->isEmpty()) {
            return ['registros' => [], 'nota' => 'No hay nada en la auditoría que coincida.'];
        }

        return [
            'registros' => $registros->map(fn ($r) => [
                'cuando' => $r->created_at->toDateTimeString(),
                'quien' => $r->usuario?->name ?? 'Sistema',
                'accion' => $r->accion,
                'entidad' => $r->entidad,
                'descripcion' => $r->descripcion,
            ])->all(),
        ];
    }

    private static function verPapelera(User $usuario): array
    {
        if (! $usuario->tienePermiso('papelera.ver')) {
            return ['error' => 'Esta cuenta no tiene permiso para ver la papelera.'];
        }

        $items = (new PapeleraController)->obtenerItems();

        if (empty($items)) {
            return ['items' => [], 'nota' => 'La papelera está vacía.'];
        }

        return [
            'items' => array_map(fn (array $item) => [
                'tipo' => $item['tipo'],
                'descripcion' => $item['descripcion'],
                'dias_para_purgarse' => max(0, now()->diffInDays($item['se_purga_en'])),
            ], $items),
        ];
    }

    // Igual que resolverProducto(), pero contra lo que esté en la papelera
    // (onlyTrashed) y contra Producto o User según el tipo pedido —
    // "observaciones" no tiene un nombre claro para buscar por texto, así
    // que ese caso se rechaza con un mensaje en vez de intentar adivinar.
    private static function resolverEnPapelera(string $tipo, string $busqueda): Producto|User|array
    {
        if (trim($busqueda) === '') {
            return ['error' => 'Falta qué buscar en la papelera.'];
        }

        $query = match ($tipo) {
            'productos' => Producto::onlyTrashed()->where(
                fn ($q) => $q->where('nombre', 'LIKE', "%{$busqueda}%")->orWhere('codigo', 'LIKE', "%{$busqueda}%"),
            ),
            'usuarios' => User::onlyTrashed()->where(
                fn ($q) => $q->where('name', 'LIKE', "%{$busqueda}%")->orWhere('email', 'LIKE', "%{$busqueda}%"),
            ),
            default => null,
        };

        if ($query === null) {
            return ['error' => 'Para restaurar una observación, dile al usuario que lo haga desde la pantalla de Papelera — no tiene un nombre claro para buscarla por texto.'];
        }

        $coincidencias = $query->get();

        if ($coincidencias->isEmpty()) {
            return ['error' => "No encontré en la papelera nada que coincida con \"{$busqueda}\"."];
        }

        if ($coincidencias->count() > 1) {
            $campo = $tipo === 'productos' ? 'nombre' : 'name';
            $nombres = $coincidencias->pluck($campo)->implode(', ');

            return ['error' => "Hay varias coincidencias en la papelera: {$nombres}. Pregúntale al usuario cuál exactamente."];
        }

        return $coincidencias->first();
    }

    // Mismo doble permiso que PapeleraController::restaurar() (genérico +
    // específico del tipo, ver PapeleraController::PERMISO_POR_TIPO) — el
    // chatbot no es un atajo para saltarse esa regla.
    private static function restaurarDePapelera(User $usuario, array $argumentos): array
    {
        if (! $usuario->tienePermiso('papelera.restaurar')) {
            return ['error' => 'Esta cuenta no tiene permiso para restaurar de la papelera.'];
        }

        $tipo = (string) ($argumentos['tipo'] ?? '');
        $permisoDelTipo = PapeleraController::PERMISO_POR_TIPO[$tipo] ?? null;

        if ($permisoDelTipo === null) {
            return ['error' => 'Tipo desconocido. Usa "productos" o "usuarios".'];
        }

        if (! $usuario->tienePermiso($permisoDelTipo)) {
            return ['error' => "Esta cuenta no tiene el permiso {$permisoDelTipo}, necesario para restaurar este tipo de elemento."];
        }

        $registro = self::resolverEnPapelera($tipo, (string) ($argumentos['busqueda'] ?? ''));
        if (is_array($registro)) {
            return $registro;
        }

        (new PapeleraController)->restaurarRegistro($usuario->id, $tipo, $registro->id);

        $descripcion = $tipo === 'productos' ? $registro->nombre : $registro->name;

        return ['ok' => true, 'mensaje' => "Se restauró: {$descripcion}."];
    }
}
