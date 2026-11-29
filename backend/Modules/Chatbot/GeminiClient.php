<?php

namespace Modules\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

// Cliente mínimo para la API REST de Gemini (generateContent) — mismo
// criterio que Modules\Auth\BrevoMailer: HTTP directo, aislado en un solo
// archivo, sin un SDK de por medio que no hace falta para esto.
class GeminiClient
{
    // Códigos que vale la pena reintentar: 429 (límite de uso) y 500/503
    // (saturación momentánea de Gemini) — se confirmó en producción que
    // Gemini a veces responde 503 "high demand" y se recupera en segundos.
    private const CODIGOS_REINTENTABLES = [429, 500, 503];

    /**
     * @param  array<int, array<string, mixed>>  $contents  El historial completo de la conversación (contents de Gemini).
     * @param  array<int, array<string, mixed>>  $herramientas  Declaraciones de function calling.
     * @return array<string, mixed> La respuesta cruda de Gemini ya decodificada.
     */
    public function generarContenido(array $contents, array $herramientas, string $instruccionDeSistema): array
    {
        $modelo = config('services.gemini.model');
        $apiKey = config('services.gemini.api_key');

        if (! $apiKey) {
            throw new RuntimeException('GEMINI_API_KEY no está configurada.');
        }

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout(45)
                ->retry(2, 2000, function (\Throwable $exception) {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    return $exception instanceof RequestException
                        && in_array($exception->response->status(), self::CODIGOS_REINTENTABLES, true);
                })
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$modelo}:generateContent", [
                    'contents' => $contents,
                    'tools' => [['functionDeclarations' => $herramientas]],
                    'systemInstruction' => ['parts' => [['text' => $instruccionDeSistema]]],
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('No se pudo conectar con el asistente de IA (se agotó el tiempo de espera). Intenta de nuevo en unos segundos.', previous: $e);
        } catch (RequestException $e) {
            if (in_array($e->response->status(), self::CODIGOS_REINTENTABLES, true)) {
                throw new RuntimeException('El asistente de IA está saturado en este momento. Intenta de nuevo en unos segundos.', previous: $e);
            }

            throw new RuntimeException('Gemini respondió con error: '.$e->response->body(), previous: $e);
        }

        return $response->json();
    }
}
