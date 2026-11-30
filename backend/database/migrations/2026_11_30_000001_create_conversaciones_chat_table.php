<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversaciones_chat', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Se genera a partir del primer mensaje — no hay formulario para
            // ponerle título a mano.
            $table->string('titulo');
            // El mismo array que entiende Groq (role system/user/assistant/
            // tool) — se guarda tal cual, sin tabla aparte por mensaje, igual
            // de simple que como ya viajaba entre el frontend y el backend.
            $table->json('historial');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversaciones_chat');
    }
};
