<?php

namespace App\Models;

use App\Core\Model;

/** Tabela rate_limits (migration 004). Acesso pelo App\Core\RateLimiter; o hit() atomico e SQL puro. */
class RateLimit extends Model
{
    protected $table = 'rate_limits';
    protected $fillable = ['rate_key', 'attempts', 'expires_at'];
    protected $timestamps = false;
}
