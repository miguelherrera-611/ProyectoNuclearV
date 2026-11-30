<?php

namespace Modules\Chatbot;

use Illuminate\Http\Request;

class ChatbotController
{
    // Tope de ida-y-vueltas con herramientas por mensaje — si el modelo se
    // queda pidiendo funciones sin parar, esto corta en vez de colgar la
    // petición indefinidamente.
    private const MAX_PASOS = 6;

    public function __construct(private GroqClient $groq) {}

    public function mensaje(Request $request)
    {
        $data = $request->validate([
            'mensaje' => ['required', 'string', 'max:2000'],
            // El frontend manda de vuelta los mensajes completos que le
            // entregamos la vez anterior — no hay sesión de chat guardada en
            // el servidor, cada petición trae toda la conversación. No
            // incluye el mensaje "system" (se agrega de nuevo en cada
            // petición, no hace falta guardarlo ni mandarlo de vuelta).
            'historial' => ['sometimes', 'array'],
        ]);

        $historial = $data['historial'] ?? [];
        $historial[] = ['role' => 'user', 'content' => $data['mensaje']];

        for ($paso = 0; $paso < self::MAX_PASOS; $paso++) {
            $mensajes = [
                ['role' => 'system', 'content' => Herramientas::instruccionDeSistema()],
                ...$historial,
            ];

            try {
                $respuesta = $this->groq->generarContenido($mensajes, Herramientas::declaraciones());
            } catch (\Throwable $e) {
                return response()->json(['message' => 'No se pudo contactar al asistente: '.$e->getMessage()], 502);
            }

            $turnoModelo = $respuesta['choices'][0]['message'] ?? null;

            if (! $turnoModelo) {
                return response()->json(['message' => 'El asistente no devolvió una respuesta.'], 502);
            }

            $historial[] = $turnoModelo;

            $llamadas = $turnoModelo['tool_calls'] ?? [];

            if (empty($llamadas)) {
                return response()->json(['data' => [
                    'respuesta' => $turnoModelo['content'] ?? 'No tengo una respuesta para eso.',
                    'historial' => $historial,
                ]]);
            }

            // El formato de OpenAI/Groq pide un mensaje "tool" separado por
            // cada tool_call, aunque hayan venido varias en el mismo turno.
            foreach ($llamadas as $llamada) {
                $argumentos = json_decode($llamada['function']['arguments'] ?? '{}', true) ?? [];
                $resultado = Herramientas::ejecutar($request->user(), $llamada['function']['name'], $argumentos);

                $historial[] = [
                    'role' => 'tool',
                    'tool_call_id' => $llamada['id'],
                    'content' => json_encode($resultado),
                ];
            }
        }

        return response()->json(['message' => 'El asistente no pudo terminar la solicitud (demasiados pasos).'], 500);
    }
}
