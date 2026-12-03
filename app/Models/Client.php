<?php

namespace App\Models;

use App\Core\Model;

/**
 * Tabela clients (migration 013). Acesso pelo App\Repositories\ClientRepository.
 * document guarda o CPF ou CNPJ ja formatado (CNPJ pode ter letras: e texto, nunca numero).
 * credit_limit_cents em centavos; contract_* apontam para o arquivo num disco (docs/arquivos.md).
 */
class Client extends Model
{
    public const PERSON = 'pf';
    public const COMPANY = 'pj';

    protected $table = 'clients';
    protected $fillable = [
        'person_type', 'name', 'document', 'email', 'phone', 'cep', 'birth_date', 'credit_limit_cents', 'notes',
        'contract_disk', 'contract_path', 'contract_mime', 'contract_size', 'contract_name',
    ];
    protected $uuidColumn = 'uuid';
}
