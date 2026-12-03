<?php

namespace App\Models;

use App\Core\Model;

/** Tabela password_resets (migration 005). Acesso pelo App\Repositories\PasswordResetRepository. */
class PasswordReset extends Model
{
    protected $table = 'password_resets';
    protected $fillable = ['email', 'token_hash', 'expires_at', 'created_at'];
    protected $timestamps = false;
}
