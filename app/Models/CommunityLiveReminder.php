<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** C14: tabla pivote sin id (clave unica post_id + user_id); escribir con DB::table. */
class CommunityLiveReminder extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'community_live_reminders';

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime', 'notified_at' => 'datetime'];

    public function post()
    {
        return $this->belongsTo(CommunityPost::class, 'post_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
