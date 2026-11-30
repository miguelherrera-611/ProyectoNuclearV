<?php

namespace Modules\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

// Cliente mínimo para la API de Groq (compatible con el formato de Chat
// Completions de OpenAI, con tool use) — mismo criterio que
// Modules\Auth\BrevoMailer: HTTP directo, aislado en un solo archivo, sin
// SDK de por medio que no hace falta para esto.
class GroqClient
{
    // 429 (límite de uso) y 500/503 (saturación momentánea) vale la pena
    // reintentarlos — no son errores permanentes.
    private const CODIGOS_REINTENTABLES = [429, 500, 503];

    /**
     * @param  array<int, array<string, mixed>>  $mensajes  El historial completo (formato OpenAI: role system/user/assistant/tool).
     * @param  array<int, array<string, mixed>>  $herramientas  Declaraciones de las herramientas (name/description/parameters).
     * @return array<string, mixed> La respuesta cruda de Groq ya decodificada.
     */
    public function generarContenido(array $mensajes, array $herramientas): array
    {
        $modelo = config('services.groq.model');
        $apiKey = config('services.groq.api_key');

        if (! $apiKey) {
            throw new RuntimeException('GROQ_API_KEY no está configurada.');
        }

        try {
            $response = Http::withToken($apiKey)
                ->timeout(45)
                ->retry(2, 2000, function (\Throwable $exception) {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    return $exception instanceof RequestException
                        && in_array($exception->response->status(), self::CODIGOS_REINTENTABLES, true);
                })
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $modelo,
                    'messages' => $mensajes,
                    'tools' => array_map(
                        fn (array $h) => ['type' => 'function', 'function' => $h],
                        $herramientas,
                    ),
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('No se pudo conectar con el asistente de IA (se agotó el tiempo de espera). Intenta de nuevo en unos segundos.', previous: $e);
        } catch (RequestException $e) {
            if (in_array($e->response->status(), self::CODIGOS_REINTENTABLES, true)) {
                throw new RuntimeException('El asistente de IA está saturado en este momento. Intenta de nuevo en unos segundos.', previous: $e);
            }

            throw new RuntimeException('Groq respondió con error: '.$e->response->body(), previous: $e);
        }

        return $response->json();
    }
}
