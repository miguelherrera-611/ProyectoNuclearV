<?php

namespace Tests\Feature\Chatbot;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\User;
use Modules\Chatbot\Conversacion;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConversacionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function solo_lista_las_conversaciones_del_usuario_que_pide(): void
    {
        $yo = User::factory()->create();
        $otro = User::factory()->create();

        Conversacion::create(['user_id' => $yo->id, 'titulo' => 'Mía', 'historial' => []]);
        Conversacion::create(['user_id' => $otro->id, 'titulo' => 'De otro', 'historial' => []]);

        $response = $this->withToken($yo->createToken('t')->plainTextToken)
            ->getJson('/api/chatbot/conversaciones');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.titulo', 'Mía');
    }

    #[Test]
    public function puede_ver_su_propia_conversacion(): void
    {
        $yo = User::factory()->create();
        $conversacion = Conversacion::create([
            'user_id' => $yo->id,
            'titulo' => 'Mía',
            'historial' => [['role' => 'user', 'content' => 'hola']],
        ]);

        $this->withToken($yo->createToken('t')->plainTextToken)
            ->getJson("/api/chatbot/conversaciones/{$conversacion->id}")
            ->assertOk()
            ->assertJsonPath('data.titulo', 'Mía');
    }

    #[Test]
    public function no_puede_ver_la_conversacion_de_otro_usuario(): void
    {
        $yo = User::factory()->create();
        $otro = User::factory()->create();
        $conversacion = Conversacion::create(['user_id' => $otro->id, 'titulo' => 'De otro', 'historial' => []]);

        $this->withToken($yo->createToken('t')->plainTextToken)
            ->getJson("/api/chatbot/conversaciones/{$conversacion->id}")
            ->assertNotFound();
    }

    #[Test]
    public function puede_eliminar_su_propia_conversacion(): void
    {
        $yo = User::factory()->create();
        $conversacion = Conversacion::create(['user_id' => $yo->id, 'titulo' => 'Mía', 'historial' => []]);

        $this->withToken($yo->createToken('t')->plainTextToken)
            ->deleteJson("/api/chatbot/conversaciones/{$conversacion->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('conversaciones_chat', ['id' => $conversacion->id]);
    }

    #[Test]
    public function no_puede_eliminar_la_conversacion_de_otro_usuario(): void
    {
        $yo = User::factory()->create();
        $otro = User::factory()->create();
        $conversacion = Conversacion::create(['user_id' => $otro->id, 'titulo' => 'De otro', 'historial' => []]);

        $this->withToken($yo->createToken('t')->plainTextToken)
            ->deleteJson("/api/chatbot/conversaciones/{$conversacion->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('conversaciones_chat', ['id' => $conversacion->id]);
    }

    #[Test]
    public function requiere_autenticacion(): void
    {
        $this->getJson('/api/chatbot/conversaciones')->assertUnauthorized();
    }
}
