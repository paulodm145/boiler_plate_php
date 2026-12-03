<?php

namespace App\Repositories;

use App\Database\Database;
use App\Database\Page;
use App\Database\Paginator;
use App\Http\ListQuery;
use App\Models\Client;
use App\Search\Search;

class ClientRepository extends Repository
{
    /** Colunas ordenaveis da listagem: chave da URL => coluna. */
    public const SORTABLE = ['name' => 'name', 'document' => 'document', 'credit' => 'credit_limit_cents', 'created' => 'created_at'];

    /** O que sai do repositorio: nunca o id interno. */
    private const PUBLIC_COLUMNS = [
        'uuid', 'person_type', 'name', 'document', 'email', 'phone', 'cep', 'birth_date', 'credit_limit_cents', 'notes',
        'contract_disk', 'contract_path', 'contract_mime', 'contract_size', 'contract_name', 'created_at', 'updated_at',
    ];

    private const LIST_COLUMNS = 'uuid, person_type, name, document, email, phone, credit_limit_cents, contract_path, created_at';

    protected string $model = Client::class;

    /** A conexao desta tabela, para o Service abrir a transacao e agendar o afterCommit(). */
    public function database(): Database
    {
        return $this->database;
    }

    /**
     * Listagem do admin. A busca textual (nome, e-mail, observacoes) vai pelo Search
     * (FULLTEXT no MySQL, tsvector no Postgres); CPF/CNPJ digitado busca pelo documento.
     */
    public function paginate(ListQuery $list, string $personType = ''): Page
    {
        [$where, $params] = $this->filters($list->search(), $personType);

        return Paginator::sql($this->database, 'SELECT ' . self::LIST_COLUMNS . ' FROM clients' . $where, $params, $list, 'id ASC');
    }

    /** Mesmos filtros da listagem, sem paginar (exportacao). Limite de seguranca em $max linhas. */
    public function export(string $search, string $personType = '', int $max = 5000): array
    {
        [$where, $params] = $this->filters($search, $personType);

        return $this->database->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ', cep, birth_date FROM clients' . $where . ' ORDER BY name ASC, id ASC LIMIT ' . $max,
            $params
        );
    }

    public function findByUuid(string $uuid): ?array
    {
        return $this->query()->select('id', ...self::PUBLIC_COLUMNS)->where('uuid', $uuid)->first()?->toArray();
    }

    public function findByDocument(string $document): ?array
    {
        return $this->query()->select('id', 'uuid')->where('document', $document)->first()?->toArray();
    }

    /** @return array{uuid: string} */
    public function create(array $data): array
    {
        $client = $this->query()->create($data);

        return ['uuid' => (string) $client->uuid];
    }

    public function update(int $id, array $data): void
    {
        $this->query()->where('id', $id)->update($data + ['updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function delete(int $id): void
    {
        $this->query()->where('id', $id)->delete();
    }

    /** Totais do painel: uma consulta agregada, em SQL puro. */
    public function totals(): array
    {
        $row = $this->database->fetch(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN person_type = 'pf' THEN 1 ELSE 0 END) AS people,
                    SUM(CASE WHEN person_type = 'pj' THEN 1 ELSE 0 END) AS companies,
                    COALESCE(SUM(credit_limit_cents), 0) AS credit_cents
               FROM clients"
        ) ?? [];

        return [
            'total' => (int) ($row['total'] ?? 0),
            'people' => (int) ($row['people'] ?? 0),
            'companies' => (int) ($row['companies'] ?? 0),
            'credit_cents' => (int) ($row['credit_cents'] ?? 0),
        ];
    }

    /** @return array{0: string, 1: array} " WHERE ..." e parametros (um placeholder por ocorrencia). */
    private function filters(string $search, string $personType): array
    {
        $conditions = [];
        $params = [];

        if (in_array($personType, [Client::PERSON, Client::COMPANY], true)) {
            $conditions[] = 'person_type = :person_type';
            $params['person_type'] = $personType;
        }

        $documentLike = $this->documentFragment($search);

        if ($documentLike !== null) {
            // Compara so os caracteres: "123.456" e "123456" acham o mesmo documento.
            $conditions[] = "REPLACE(REPLACE(REPLACE(document, '.', ''), '-', ''), '/', '') LIKE :document";
            $params['document'] = '%' . $documentLike . '%';
        } elseif (($text = Search::for('clients', $search, $this->database)) !== null) {
            // So o WHERE: o "order" da busca usa outro placeholder (search_query2) que a
            // contagem do Paginator nao leva; a ordem e a escolhida na listagem.
            $conditions[] = $text['where'];
            $params['search_query'] = $text['params']['search_query'];
        }

        return [$conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * Termo que parece um pedaco de CPF/CNPJ (so digitos e pontuacao de documento, com
     * pelo menos 3 digitos) vira busca no documento, sem a pontuacao. Devolve null se nao parece.
     */
    private function documentFragment(string $search): ?string
    {
        $search = trim($search);

        if (preg_match('/^[0-9.\-\/]+$/', $search) !== 1 || preg_match_all('/\d/', $search) < 3) {
            return null;
        }

        return (string) preg_replace('/\D/', '', $search);
    }
}
