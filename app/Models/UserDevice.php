<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * C12: dispositivo ligado a una cuenta (cookie oc_device). Ver App\Services\UserDeviceService.
 */
class UserDevice extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'user_agent', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected $casts = ['last_used_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
