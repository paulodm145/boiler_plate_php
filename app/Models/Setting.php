<?php

namespace App\Models;

use App\Core\Model;

/** Tabela settings (chave/valor, migration 002). Acesso pelo App\Repositories\SettingRepository. */
class Setting extends Model
{
    protected $table = 'settings';
    protected $fillable = ['setting_key', 'setting_value'];
    protected $timestamps = false;
}
