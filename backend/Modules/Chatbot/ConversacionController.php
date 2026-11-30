<?php

namespace Modules\Chatbot;

use Illuminate\Http\Request;

class ConversacionController
{
    public function index(Request $request)
    {
        $conversaciones = Conversacion::where('user_id', $request->user()->id)
            ->orderByDesc('updated_at')
            ->get(['id', 'titulo', 'updated_at']);

        return response()->json(['data' => $conversaciones]);
    }

    public function show(Request $request, Conversacion $conversacion)
    {
        if ($conversacion->user_id !== $request->user()->id) {
            abort(404);
        }

        return response()->json(['data' => $conversacion]);
    }

    public function destroy(Request $request, Conversacion $conversacion)
    {
        if ($conversacion->user_id !== $request->user()->id) {
            abort(404);
        }

        $conversacion->delete();

        return response()->json(null, 204);
    }
}
