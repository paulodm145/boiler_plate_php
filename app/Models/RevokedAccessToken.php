<?php

namespace App\Models;

use App\Core\Model;

/** Tabela revoked_access_tokens (migration 011, ADR 0001): a chave e o jti do token. */
class RevokedAccessToken extends Model
{
    protected $table = 'revoked_access_tokens';
    protected $primaryKey = 'jti';
    protected bool $incrementing = false;
    protected $fillable = ['jti', 'expires_at'];
    protected $timestamps = false;
}
