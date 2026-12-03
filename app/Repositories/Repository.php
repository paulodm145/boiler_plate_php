<?php

namespace App\Repositories;

use App\Core\QueryBuilder;
use App\Database\Database;

/**
 * Base dos repositorios. A conexao e a do Model da tabela ($model), que e
 * quem declara $connection (como no Laravel): o repositorio nao repete isso.
 *
 * O construtor aceita uma troca pontual, como o User::on() do Laravel: uma
 * Database (testes, ou duas sessoes ao mesmo tempo) ou o nome de uma conexao.
 * Sem argumento, vale a conexao do Model. SQL puro usa $this->database, que
 * e sempre a mesma conexao do query().
 */
abstract class Repository
{
    /** @var class-string<\App\Core\Model> */
    protected string $model;

    protected Database $database;

    public function __construct(Database|string|null $database = null)
    {
        $this->database = match (true) {
            $database instanceof Database => $database,
            is_string($database) => Database::connection($database),
            default => $this->model::connection(),
        };
    }

    /** Consulta nova sobre a tabela do Model, nesta conexao. */
    protected function query(): QueryBuilder
    {
        return $this->model::on($this->database);
    }
}
