<?php

use Illuminate\Support\Facades\Route;
use Modules\Chatbot\ChatbotController;

// Cualquier usuario autenticado puede conversar con el asistente (consultas
// de solo lectura) — "guardar_observacion" sí exige el permiso
// observaciones.capturar, pero eso se revisa adentro de la herramienta
// (Herramientas::guardarObservacion), no acá: así cualquiera puede preguntar
// aunque no pueda escribir.
Route::middleware('auth:sanctum')->post('/chatbot/mensaje', [ChatbotController::class, 'mensaje']);
