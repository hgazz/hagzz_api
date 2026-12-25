<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A Google or Apple account that signs in as a user. */
class UserIdentity extends Model
{
    protected $fillable = ['user_id', 'provider', 'subject', 'email'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
