<?php

namespace App\Models;

use App\Core\Model;

/**
 * Tabela users (migrations 001, 003 e 012). Acesso pelo App\Repositories\UserRepository.
 * token_version nao e fillable: so sobe por increment() (ADR 0001).
 */
class User extends Model
{
    protected $table = 'users';
    protected $fillable = ['name', 'email', 'password'];
    protected $uuidColumn = 'uuid';
}
