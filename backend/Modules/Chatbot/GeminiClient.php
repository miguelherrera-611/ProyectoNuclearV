<?php

namespace Modules\Chatbot;

use Illuminate\Support\Facades\Http;
use RuntimeException;

// Cliente mínimo para la API REST de Gemini (generateContent) — mismo
// criterio que Modules\Auth\BrevoMailer: HTTP directo, aislado en un solo
// archivo, sin un SDK de por medio que no hace falta para esto.
class GeminiClient
{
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

        $response = Http::withHeaders([
            'x-goog-api-key' => $apiKey,
            'Content-Type' => 'application/json',
        ])->post("https://generativelanguage.googleapis.com/v1beta/models/{$modelo}:generateContent", [
            'contents' => $contents,
            'tools' => [['functionDeclarations' => $herramientas]],
            'systemInstruction' => ['parts' => [['text' => $instruccionDeSistema]]],
        ]);

        if ($response->failed()) {
            throw new RuntimeException('Gemini respondió con error: '.$response->body());
        }

        return $response->json();
    }
}
