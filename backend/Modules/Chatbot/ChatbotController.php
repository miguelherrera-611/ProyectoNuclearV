<?php

namespace Modules\Chatbot;

use Illuminate\Http\Request;

class ChatbotController
{
    // Tope de ida-y-vueltas con herramientas por mensaje — si el modelo se
    // queda pidiendo funciones sin parar, esto corta en vez de colgar la
    // petición indefinidamente.
    private const MAX_PASOS = 6;

    public function __construct(private GeminiClient $gemini) {}

    public function mensaje(Request $request)
    {
        $data = $request->validate([
            'mensaje' => ['required', 'string', 'max:2000'],
            // El frontend manda de vuelta el "contents" completo que le
            // entregamos la vez anterior — no hay sesión de chat guardada en
            // el servidor, cada petición trae toda la conversación.
            'historial' => ['sometimes', 'array'],
        ]);

        $contents = $data['historial'] ?? [];
        $contents[] = ['role' => 'user', 'parts' => [['text' => $data['mensaje']]]];

        for ($paso = 0; $paso < self::MAX_PASOS; $paso++) {
            try {
                $respuesta = $this->gemini->generarContenido($contents, Herramientas::declaraciones(), Herramientas::instruccionDeSistema());
            } catch (\Throwable $e) {
                return response()->json(['message' => 'No se pudo contactar al asistente: '.$e->getMessage()], 502);
            }

            $turnoModelo = $respuesta['candidates'][0]['content'] ?? null;

            if (! $turnoModelo) {
                return response()->json(['message' => 'El asistente no devolvió una respuesta.'], 502);
            }

            $contents[] = $turnoModelo;

            $parteConFuncion = collect($turnoModelo['parts'] ?? [])->first(fn ($p) => isset($p['functionCall']));

            if (! $parteConFuncion) {
                $texto = collect($turnoModelo['parts'] ?? [])->pluck('text')->filter()->implode("\n");

                return response()->json(['data' => [
                    'respuesta' => $texto !== '' ? $texto : 'No tengo una respuesta para eso.',
                    'historial' => $contents,
                ]]);
            }

            $llamada = $parteConFuncion['functionCall'];
            $resultado = Herramientas::ejecutar($request->user(), $llamada['name'], $llamada['args'] ?? []);

            // El "role" de un turno con functionResponse es "function" —
            // distinto de "user" (persona) y "model" (el asistente).
            $contents[] = [
                'role' => 'function',
                'parts' => [[
                    'functionResponse' => [
                        'name' => $llamada['name'],
                        'response' => $resultado,
                    ],
                ]],
            ];
        }

        return response()->json(['message' => 'El asistente no pudo terminar la solicitud (demasiados pasos).'], 500);
    }
}
