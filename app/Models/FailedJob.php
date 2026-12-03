<?php

namespace App\Models;

use App\Core\Model;

/** Tabela failed_jobs (migration 008). Acesso pelo App\Queue\FailedJobRepository. */
class FailedJob extends Model
{
    protected $table = 'failed_jobs';
    protected $fillable = ['uuid', 'queue', 'payload', 'exception', 'failed_at'];
    protected $uuidColumn = 'uuid';
    protected $timestamps = false;
}
