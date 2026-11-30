<?php

namespace Modules\Chatbot;

use Illuminate\Database\Eloquent\Model;
use Modules\Auth\User;

class Conversacion extends Model
{
    protected $table = 'conversaciones_chat';

    protected $fillable = [
        'user_id',
        'titulo',
        'historial',
    ];

    protected function casts(): array
    {
        return [
            'historial' => 'array',
        ];
    }

    public function usuario()
    {
        return $this->belongsTo(User::class);
    }
}
