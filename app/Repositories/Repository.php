<?php

namespace App\Repositories;

use App\Database\Database;

/**
 * Base dos repositorios: resolve a conexao. Sem argumento, usa a conexao
 * nomeada em $connection (null = a default de config/database.php); com um
 * nome, a conexao com esse nome; com uma Database, ela mesma (testes).
 */
abstract class Repository
{
    protected ?string $connection = null;

    protected Database $database;

    public function __construct(Database|string|null $database = null)
    {
        $this->database = $database instanceof Database
            ? $database
            : Database::connection($database ?? $this->connection);
    }
}
