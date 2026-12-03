<?php

namespace App\Models;

use App\Core\Model;

/**
 * Tabela refresh_tokens (migration 010, ADR 0001). Acesso pelo
 * App\Repositories\RefreshTokenRepository. As datas vem do Clock injetado,
 * por isso sem timestamps automaticos.
 */
class RefreshToken extends Model
{
    protected $table = 'refresh_tokens';
    protected $fillable = [
        'user_id', 'token_hash', 'family_id', 'token_version', 'expires_at',
        'user_agent', 'ip_address', 'created_at', 'updated_at',
    ];
    protected $timestamps = false;
}
