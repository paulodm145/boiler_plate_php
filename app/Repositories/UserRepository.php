<?php

namespace App\Repositories;

use App\Helpers\Uuid;
use App\Database\Page;
use App\Database\Paginator;
use App\Http\ListQuery;

class UserRepository extends Repository
{
    /** Colunas ordenaveis da listagem: chave da URL => coluna. */
    public const SORTABLE = ['name' => 'name', 'email' => 'email', 'created' => 'created_at'];

    public function findByEmail(string $email): ?array
    {
        return $this->database->fetch(
            'SELECT id, uuid, name, email, password FROM users WHERE '
                . $this->database->dialect()->lowerEquals('email', 'email') . ' LIMIT 1',
            ['email' => $email]
        );
    }

    public function findByUuid(string $uuid): ?array
    {
        return $this->database->fetch(
            'SELECT id, uuid, name, email FROM users WHERE uuid = :uuid LIMIT 1',
            ['uuid' => $uuid]
        );
    }

    public function all(): array
    {
        return $this->database->fetchAll('SELECT id, uuid, name, email, created_at FROM users ORDER BY name');
    }

    /** Listagem do admin: busca por nome ou e-mail, sem id interno nem hash. */
    public function paginate(ListQuery $list): Page
    {
        $sql = 'SELECT uuid, name, email, created_at FROM users';
        $params = [];

        if ($list->search() !== '') {
            // Um placeholder por ocorrencia: com prepares nativos o mesmo nome nao pode repetir.
            $like = $this->database->dialect()->like();
            $sql .= ' WHERE name ' . $like . ' :q_name OR email ' . $like . ' :q_email';
            $params = ['q_name' => '%' . $list->search() . '%', 'q_email' => '%' . $list->search() . '%'];
        }

        return Paginator::sql($this->database, $sql, $params, $list, 'id ASC');
    }

    public function count(): int
    {
        return (int) $this->database->fetch('SELECT COUNT(*) AS total FROM users')['total'];
    }

    public function find(int $id): ?array
    {
        return $this->database->fetch(
            'SELECT id, uuid, name, email FROM users WHERE id = :id LIMIT 1',
            ['id' => $id]
        );
    }

    public function create(array $data): void
    {
        $this->database->execute(
            'INSERT INTO users (uuid, name, email, password) VALUES (:uuid, :name, :email, :password)',
            [
                'uuid' => Uuid::v4(),
                'name' => trim($data['name']),
                'email' => trim($data['email']),
                'password' => password_hash((string) $data['password'], PASSWORD_DEFAULT),
            ]
        );
    }

    public function update(int $id, array $data): void
    {
        $params = [
            'name' => trim($data['name']),
            'email' => trim($data['email']),
            'id' => $id,
        ];
        $passwordSql = '';

        if (trim((string) ($data['password'] ?? '')) !== '') {
            // Senha nova invalida os tokens da API ja emitidos (ADR 0001): a versao
            // sobe no mesmo UPDATE, para nenhum caminho de troca de senha esquecer.
            $passwordSql = ', password = :password, token_version = token_version + 1';
            $params['password'] = password_hash((string) $data['password'], PASSWORD_DEFAULT);
        }

        $this->database->execute(
            'UPDATE users SET name = :name, email = :email' . $passwordSql . ', updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            $params
        );
    }

    public function delete(int $id): void
    {
        $this->database->execute('DELETE FROM users WHERE id = :id', ['id' => $id]);
    }

    /** Troca a senha e sobe token_version (invalida access e refresh tokens da API, ADR 0001). */
    public function updatePassword(int $id, string $plainPassword): void
    {
        $this->database->execute(
            'UPDATE users SET password = :password, token_version = token_version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            ['password' => password_hash($plainPassword, PASSWORD_DEFAULT), 'id' => $id]
        );
    }

    /*
     * As buscas acima NAO leem token_version de proposito: no deploy por FTP o
     * codigo chega antes da migration 008, e o login do painel (que roda a
     * migration em /admin/atualizar) nao pode depender da coluna nova.
     */

    /** Usuario para a API (JWT): sem senha, com token_version. */
    public function findForTokenByUuid(string $uuid): ?array
    {
        return $this->database->fetch(
            'SELECT id, uuid, name, email, token_version FROM users WHERE uuid = :uuid LIMIT 1',
            ['uuid' => $uuid]
        );
    }

    public function findForTokenById(int $id): ?array
    {
        return $this->database->fetch(
            'SELECT id, uuid, name, email, token_version FROM users WHERE id = :id LIMIT 1',
            ['id' => $id]
        );
    }

    /** Sobe token_version sem trocar a senha (logout de todos os dispositivos). */
    public function incrementTokenVersion(int $id): void
    {
        $this->database->execute(
            'UPDATE users SET token_version = token_version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            ['id' => $id]
        );
    }

    public function verifyPassword(string $plain, array $user): bool
    {
        $hash = (string) ($user['password'] ?? '');

        if ($hash === '') {
            return false;
        }

        if (password_verify($plain, $hash)) {
            return true;
        }

        if (strlen($hash) === 32 && hash_equals($hash, md5($plain))) {
            $this->database->execute(
                'UPDATE users SET password = :password, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [
                    'password' => password_hash($plain, PASSWORD_DEFAULT),
                    'id' => (int) $user['id'],
                ]
            );

            return true;
        }

        return false;
    }

    public function deleteByEmail(string $email): void
    {
        $this->database->execute('DELETE FROM users WHERE email = :email', ['email' => $email]);
    }
}
