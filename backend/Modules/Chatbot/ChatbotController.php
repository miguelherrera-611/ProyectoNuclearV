<?php

namespace Modules\Chatbot;

use Illuminate\Http\Request;
use Modules\Auth\User;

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
            // Si viene, la conversación se carga de la base de datos (tiene
            // que ser del usuario que hace la petición) y se actualiza al
            // final; si no viene, se crea una nueva.
            'conversacion_id' => ['nullable', 'integer', 'exists:conversaciones_chat,id'],
        ]);

        $usuario = $request->user();
        $conversacion = null;
        $historial = [];

        if (! empty($data['conversacion_id'])) {
            $conversacion = Conversacion::where('user_id', $usuario->id)->find($data['conversacion_id']);

            if (! $conversacion) {
                return response()->json(['message' => 'La conversación no existe.'], 404);
            }

            $historial = $conversacion->historial;
        }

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
                $conversacion = $this->guardar($conversacion, $usuario, $historial);

                return response()->json(['data' => [
                    'respuesta' => $turnoModelo['content'] ?? 'No tengo una respuesta para eso.',
                    'conversacion_id' => $conversacion->id,
                    'historial' => $historial,
                ]]);
            }

            // El formato de OpenAI/Groq pide un mensaje "tool" separado por
            // cada tool_call, aunque hayan venido varias en el mismo turno.
            foreach ($llamadas as $llamada) {
                $argumentos = json_decode($llamada['function']['arguments'] ?? '{}', true) ?? [];
                $resultado = Herramientas::ejecutar($usuario, $llamada['function']['name'], $argumentos);

                $historial[] = [
                    'role' => 'tool',
                    'tool_call_id' => $llamada['id'],
                    'content' => json_encode($resultado),
                ];
            }
        }

        return response()->json(['message' => 'El asistente no pudo terminar la solicitud (demasiados pasos).'], 500);
    }

    private function guardar(?Conversacion $conversacion, User $usuario, array $historial): Conversacion
    {
        if ($conversacion) {
            $conversacion->update(['historial' => $historial]);

            return $conversacion;
        }

        return Conversacion::create([
            'user_id' => $usuario->id,
            'titulo' => $this->tituloDesde($historial[0]['content'] ?? ''),
            'historial' => $historial,
        ]);
    }

    private function tituloDesde(string $primerMensaje): string
    {
        $titulo = trim($primerMensaje);

        return $titulo === '' ? 'Conversación' : mb_strimwidth($titulo, 0, 60, '…');
    }
}
