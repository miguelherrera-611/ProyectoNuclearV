<?php

use Illuminate\Support\Facades\Route;
use Modules\Chatbot\ChatbotController;
use Modules\Chatbot\ConversacionController;

// Cualquier usuario autenticado puede conversar con el asistente (consultas
// de solo lectura) — "guardar_observacion" sí exige el permiso
// observaciones.capturar, pero eso se revisa adentro de la herramienta
// (Herramientas::guardarObservacion), no acá: así cualquiera puede preguntar
// aunque no pueda escribir. Las conversaciones son del usuario que las
// creó — no hay un permiso especial para verlas, cada uno solo ve las suyas
// (revisado dentro de ConversacionController).
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/chatbot/mensaje', [ChatbotController::class, 'mensaje']);
    Route::get('/chatbot/conversaciones', [ConversacionController::class, 'index']);
    Route::get('/chatbot/conversaciones/{conversacion}', [ConversacionController::class, 'show']);
    Route::delete('/chatbot/conversaciones/{conversacion}', [ConversacionController::class, 'destroy']);
});
