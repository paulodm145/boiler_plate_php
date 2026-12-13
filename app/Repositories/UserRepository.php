<?php

namespace App\Repositories;

use App\Crud\Grid\Grid;
use App\Database\Page;
use App\Http\ListQuery;
use App\Models\User;

class UserRepository extends Repository
{
    /** Colunas ordenaveis da listagem: chave da URL => coluna. */
    public const SORTABLE = ['name' => 'name', 'email' => 'email', 'created' => 'created_at'];

    private const TOKEN_COLUMNS = ['id', 'uuid', 'name', 'email', 'token_version'];

    protected string $model = User::class;

    public function findByEmail(string $email): ?array
    {
        return $this->query()
            ->select('id', 'uuid', 'name', 'email', 'password')
            ->whereRaw($this->database->dialect()->lowerEquals('email', 'email'), ['email' => $email])
            ->first()?->toArray();
    }

    public function findByUuid(string $uuid): ?array
    {
        return $this->query()->select('id', 'uuid', 'name', 'email')->where('uuid', $uuid)->first()?->toArray();
    }

    public function all(): array
    {
        return $this->query()->select('id', 'uuid', 'name', 'email', 'created_at')->orderBy('name')->toArray();
    }

    /** Listagem do admin: busca por nome ou e-mail, sem id interno nem hash. */
    public function paginate(ListQuery $list, ?Grid $grid = null): Page
    {
        $query = $this->query()->select('uuid', 'name', 'email', 'created_at');

        if ($grid !== null) {
            $grid->apply($query, $list);
        } elseif ($list->search() !== '') {
            // Um placeholder por ocorrencia: com prepares nativos o mesmo nome nao pode repetir.
            $like = $this->database->dialect()->like();
            $query->whereRaw(
                'name ' . $like . ' :q_name OR email ' . $like . ' :q_email',
                ['q_name' => '%' . $list->search() . '%', 'q_email' => '%' . $list->search() . '%']
            );
        }

        return $query->paginate($list, 'id ASC')->map(static fn (User $user): array => $user->toArray());
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function find(int $id): ?array
    {
        return $this->query()->select('id', 'uuid', 'name', 'email')->where('id', $id)->first()?->toArray();
    }

    public function create(array $data): void
    {
        $this->query()->create([
            'name' => trim($data['name']),
            'email' => trim($data['email']),
            'password' => password_hash((string) $data['password'], PASSWORD_DEFAULT),
        ]);
    }

    public function update(int $id, array $data): void
    {
        $values = ['name' => trim($data['name']), 'email' => trim($data['email']), 'updated_at' => gmdate('Y-m-d H:i:s')];

        if (trim((string) ($data['password'] ?? '')) === '') {
            $this->query()->where('id', $id)->update($values);

            return;
        }

        // Senha nova invalida os tokens da API ja emitidos (ADR 0001): a versao
        // sobe no mesmo UPDATE, para nenhum caminho de troca de senha esquecer.
        $values['password'] = password_hash((string) $data['password'], PASSWORD_DEFAULT);
        $this->query()->where('id', $id)->increment('token_version', 1, $values);
    }

    public function delete(int $id): void
    {
        $this->query()->where('id', $id)->delete();
    }

    /** Troca a senha e sobe token_version (invalida access e refresh tokens da API, ADR 0001). */
    public function updatePassword(int $id, string $plainPassword): void
    {
        $this->query()->where('id', $id)->increment('token_version', 1, [
            'password' => password_hash($plainPassword, PASSWORD_DEFAULT),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /*
     * As buscas acima NAO leem token_version de proposito: no deploy por FTP o
     * codigo chega antes da migration 012, e o login do painel (que roda a
     * migration em /admin/atualizar) nao pode depender da coluna nova.
     */

    /** Usuario para a API (JWT): sem senha, com token_version. */
    public function findForTokenByUuid(string $uuid): ?array
    {
        return $this->query()->select(...self::TOKEN_COLUMNS)->where('uuid', $uuid)->first()?->toArray();
    }

    public function findForTokenById(int $id): ?array
    {
        return $this->query()->select(...self::TOKEN_COLUMNS)->where('id', $id)->first()?->toArray();
    }

    /** Sobe token_version sem trocar a senha (logout de todos os dispositivos). */
    public function incrementTokenVersion(int $id): void
    {
        $this->query()->where('id', $id)->increment('token_version', 1, ['updated_at' => gmdate('Y-m-d H:i:s')]);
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
            $this->query()->where('id', (int) $user['id'])->update([
                'password' => password_hash($plain, PASSWORD_DEFAULT),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

            return true;
        }

        return false;
    }

    public function deleteByEmail(string $email): void
    {
        $this->query()->where('email', $email)->delete();
    }

}
