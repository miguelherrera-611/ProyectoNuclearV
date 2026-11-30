<?php

namespace Tests\Feature\Chatbot;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Auth\User;
use Modules\Chatbot\Conversacion;
use Modules\Productos\Producto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChatbotTest extends TestCase
{
    use RefreshDatabase;

    private function tokenDe(string $rol): string
    {
        return User::factory()->create(['role' => $rol])->createToken('test')->plainTextToken;
    }

    // Respuesta de Groq (formato OpenAI) que pide ejecutar una función —
    // simula lo que devuelve chat/completions cuando decide usar tool use,
    // sin necesitar una GROQ_API_KEY real para la prueba.
    private function respuestaConLlamada(string $nombre, array $args): array
    {
        return [
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => $nombre, 'arguments' => json_encode($args)],
                    ]],
                ],
            ]],
        ];
    }

    private function respuestaConTexto(string $texto): array
    {
        return [
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => $texto],
            ]],
        ];
    }

    #[Test]
    public function guarda_una_observacion_cuando_el_modelo_pide_la_funcion_y_audita_el_cambio(): void
    {
        $token = $this->tokenDe(User::ROLE_ADMINISTRADOR);
        $producto = Producto::factory()->create(['codigo' => 'IMP-001', 'nombre' => 'Producto de prueba']);

        Http::fake([
            'api.groq.com/*' => Http::sequence()
                ->push($this->respuestaConLlamada('guardar_observacion', [
                    'producto' => 'IMP-001',
                    'periodo' => '2026-01',
                    'cantidad' => 500,
                ]))
                ->push($this->respuestaConTexto('Listo, guardé 500 unidades en enero 2026.')),
        ]);

        $response = $this->withToken($token)->postJson('/api/chatbot/mensaje', [
            'mensaje' => 'Guarda 500 unidades en enero 2026 para el producto IMP-001',
        ]);

        $response->assertOk()->assertJsonPath('data.respuesta', 'Listo, guardé 500 unidades en enero 2026.');

        $this->assertDatabaseHas('observaciones', [
            'producto_id' => $producto->id,
            'periodo' => '2026-01-01 00:00:00',
            'cantidad' => 500,
        ]);

        // El trigger de observaciones (no una llamada explícita del
        // controlador) es quien debe dejar esto en Auditoría.
        $this->assertDatabaseHas('auditorias', [
            'accion' => 'crear',
            'entidad' => 'Observacion',
        ]);
    }

    #[Test]
    public function no_guarda_nada_si_el_usuario_no_tiene_permiso_de_capturar(): void
    {
        $token = $this->tokenDe(User::ROLE_GERENTE);
        Producto::factory()->create(['codigo' => 'IMP-002', 'nombre' => 'Otro producto']);

        Http::fake([
            'api.groq.com/*' => Http::sequence()
                ->push($this->respuestaConLlamada('guardar_observacion', [
                    'producto' => 'IMP-002',
                    'periodo' => '2026-02',
                    'cantidad' => 100,
                ]))
                ->push($this->respuestaConTexto('No tienes permiso para hacer eso.')),
        ]);

        $this->withToken($token)->postJson('/api/chatbot/mensaje', [
            'mensaje' => 'Guarda 100 unidades en febrero 2026 para IMP-002',
        ])->assertOk();

        $this->assertDatabaseCount('observaciones', 0);
    }

    #[Test]
    public function un_mensaje_sin_conversacion_crea_una_nueva_y_le_pone_titulo_del_primer_mensaje(): void
    {
        $usuario = User::factory()->create(['role' => User::ROLE_GERENTE]);
        $token = $usuario->createToken('test')->plainTextToken;

        Http::fake(['api.groq.com/*' => Http::response($this->respuestaConTexto('Hola, ¿en qué te ayudo?'))]);

        $response = $this->withToken($token)->postJson('/api/chatbot/mensaje', [
            'mensaje' => '¿Cuánto vendimos el mes pasado?',
        ]);

        $response->assertOk();
        $conversacionId = $response->json('data.conversacion_id');

        $this->assertDatabaseHas('conversaciones_chat', [
            'id' => $conversacionId,
            'user_id' => $usuario->id,
            'titulo' => '¿Cuánto vendimos el mes pasado?',
        ]);
    }

    #[Test]
    public function un_mensaje_con_conversacion_id_sigue_la_misma_conversacion(): void
    {
        $usuario = User::factory()->create(['role' => User::ROLE_GERENTE]);
        $token = $usuario->createToken('test')->plainTextToken;

        $conversacion = Conversacion::create([
            'user_id' => $usuario->id,
            'titulo' => 'Conversación previa',
            'historial' => [
                ['role' => 'user', 'content' => 'hola'],
                ['role' => 'assistant', 'content' => 'hola, ¿en qué te ayudo?'],
            ],
        ]);

        Http::fake(['api.groq.com/*' => Http::response($this->respuestaConTexto('Claro, dime cuál producto.'))]);

        $response = $this->withToken($token)->postJson('/api/chatbot/mensaje', [
            'mensaje' => 'quiero ver el histórico de un producto',
            'conversacion_id' => $conversacion->id,
        ]);

        $response->assertOk()->assertJsonPath('data.conversacion_id', $conversacion->id);

        $this->assertDatabaseCount('conversaciones_chat', 1);
        $conversacion->refresh();
        $this->assertCount(4, $conversacion->historial);
    }

    #[Test]
    public function no_puede_mandar_un_mensaje_a_la_conversacion_de_otro_usuario(): void
    {
        $usuario = User::factory()->create();
        $otro = User::factory()->create();
        $token = $usuario->createToken('test')->plainTextToken;

        $conversacionDeOtro = Conversacion::create(['user_id' => $otro->id, 'titulo' => 'De otro', 'historial' => []]);

        $this->withToken($token)->postJson('/api/chatbot/mensaje', [
            'mensaje' => 'hola',
            'conversacion_id' => $conversacionDeOtro->id,
        ])->assertNotFound();
    }

    #[Test]
    public function requiere_autenticacion(): void
    {
        $this->postJson('/api/chatbot/mensaje', ['mensaje' => 'hola'])->assertUnauthorized();
    }
}
