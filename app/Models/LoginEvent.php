<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class LoginEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'method', 'logged_in_at'];

    protected function casts(): array
    {
        return ['logged_in_at' => 'datetime'];
    }

    public static function record(User $user, string $method = 'password'): void
    {
        if (! Schema::hasTable('login_events')) {
            return;
        }

        static::create([
            'user_id' => $user->id,
            'method' => $method,
            'logged_in_at' => now(),
        ]);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
