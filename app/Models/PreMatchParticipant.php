<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * C21: quien se une a un Pre Match. La unanimidad y el sellado se calculan sobre participantes.
 */
class PreMatchParticipant extends Model
{
    use HasFactory;

    protected $fillable = ['pre_match_id', 'user_id'];

    public function preMatch(): BelongsTo
    {
        return $this->belongsTo(PreMatch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
