<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * C15: respuesta de un jugador. unique(live_question_id, user_id).
 */
class LiveAnswer extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['live_question_id', 'user_id', 'option_key', 'response_ms', 'is_correct', 'points'];

    protected $casts = [
        'is_correct' => 'boolean',
        'points' => 'integer',
        'response_ms' => 'integer',
    ];

    public function question()
    {
        return $this->belongsTo(LiveQuestion::class, 'live_question_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
