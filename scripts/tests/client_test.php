<?php

declare(strict_types=1);

use App\Cache\Cache;
use App\Http\ListQuery;
use App\Http\Requests\StoreClientRequest;
use App\Mail\Mailer;
use App\Queue\Queue;
use App\Repositories\ClientRepository;
use App\Services\Client\ClientService;
use App\Services\Storage\UploadService;
use App\Storage\LocalDisk;
use App\Storage\Storage;

echo "\nClientes\n";

/**
 * Banco com fila, cache e a tabela clients da migration real (FULLTEXT no MySQL,
 * tsvector no Postgres); disco "local" trocado por um tempDir.
 *
 * @return array{0: ClientService, 1: \App\Database\Database, 2: string}
 */
function clientTestSetup(): array
{
    $db = workerTestSetup();
    runMigrationFixture($db, '009_add_search_support.sql');
    runMigrationFixture($db, '013_create_clients_table.sql');
    $root = tempDir();
    $disk = new LocalDisk($root);
    Storage::swap('local', $disk);
    $uploads = new UploadService($disk, $root . '/.staging', static fn (string $from, string $to): bool => rename($from, $to));

    return [new ClientService(new ClientRepository($db), $uploads), $db, $root];
}

function clientTestTeardown(): void
{
    Storage::reset();
    workerTestTeardown();
}

function clientData(array $overrides = []): array
{
    return $overrides + [
        'person_type' => 'pf',
        'name' => 'Ana Souza',
        'document' => '529.982.247-25',
        'email' => 'ana@exemplo.com',
        'phone' => '(11) 98765-4321',
        'cep' => '01001-000',
        'birth_date' => '1990-05-20',
        'credit_limit_cents' => 150000,
        'notes' => 'Cliente desde a feira de primavera',
    ];
}

function clientList(array $query = []): ListQuery
{
    return ListQuery::fromRequest(ClientRepository::SORTABLE, 'name', 'asc', 25, $query);
}

function clientNames(ClientService $service, array $query = [], string $type = ''): array
{
    return array_column($service->list(clientList($query), $type)->items, 'name');
}

it('StoreClientRequest exige o documento do tipo escolhido e converte para o formato do banco', function (): void {
    $errors = requestErrors(new StoreClientRequest(), ['person_type' => 'pj', 'name' => 'ACME', 'cpf' => '529.982.247-25']);
    assertSame('O campo CNPJ é obrigatório.', $errors->first('cnpj'));
    assertSame(null, $errors->first('cpf'));

    $errors = requestErrors(new StoreClientRequest(), ['person_type' => 'pf', 'name' => 'Ana', 'cpf' => '111.111.111-11']);
    assertTrue($errors->first('cpf') !== null, 'CPF invalido recusado');

    $data = (new StoreClientRequest())->validated([
        'person_type' => 'pj', 'name' => ' ACME ', 'cnpj' => '12.ABC.345/01DE-35', 'cpf' => 'ignorado',
        'email' => 'Contato@ACME.com', 'birth_date' => '24/11/2020', 'credit_limit' => '1.234,56', 'phone' => '', 'contract' => null,
    ]);
    assertSame('12.ABC.345/01DE-35', $data['document']);
    assertSame('ACME', $data['name']);
    assertSame('contato@acme.com', $data['email']);
    assertSame('2020-11-24', $data['birth_date']);
    assertSame(123456, $data['credit_limit_cents']);
    assertSame(null, $data['phone']);
    assertFalse($data['remove_contract']);
});

it('create grava o cliente, devolve so o uuid e poe as boas-vindas na fila', function (): void {
    [$service, $db] = clientTestSetup();
    $fake = Mailer::fake();

    try {
        $result = $service->create(clientData());
        assertTrue($result->isOk());
        assertSame(['uuid'], array_keys($result->data()));

        $client = $service->find($result->data()['uuid']);
        assertSame('529.982.247-25', $client['document']);
        assertSame(150000, (int) $client['credit_limit_cents']);
        assertFalse(array_key_exists('id', $client));
        assertSame(1, Queue::size('emails'));
        assertSame(null, $fake->last(), 'nada enviado no request');

        assertSame('processed', workerFor(['--queue=emails'])->runNextJob());
        assertSame('Bem-vindo(a), Ana Souza', $fake->last()->subject);
    } finally {
        Mailer::reset();
        clientTestTeardown();
    }
});

it('create sem e-mail nao enfileira nada; documento repetido e recusado', function (): void {
    [$service] = clientTestSetup();

    try {
        assertTrue($service->create(clientData(['email' => null]))->isOk());
        assertSame(0, Queue::size('emails'));

        $again = $service->create(clientData(['name' => 'Outra']));
        assertSame('document_taken', $again->code());
        assertSame('Já existe um cliente com este CPF.', $again->message());
    } finally {
        clientTestTeardown();
    }
});

it('update troca o documento so se ninguem mais usa e devolve not_found para uuid desconhecido', function (): void {
    [$service] = clientTestSetup();

    try {
        $ana = $service->create(clientData(['email' => null]))->data()['uuid'];
        $acme = $service->create(clientData(['person_type' => 'pj', 'name' => 'ACME', 'document' => '12.ABC.345/01DE-35', 'email' => null]))->data()['uuid'];

        assertSame('document_taken', $service->update($acme, clientData(['person_type' => 'pj', 'name' => 'ACME']))->code());
        assertSame('Já existe um cliente com este CNPJ.', $service->update($acme, clientData(['person_type' => 'pj', 'name' => 'ACME']))->message());

        $result = $service->update($ana, clientData(['name' => 'Ana Lima', 'credit_limit_cents' => 0]));
        assertTrue($result->isOk());
        assertSame('Ana Lima', $result->data()['name']);
        assertSame(0, (int) $result->data()['credit_limit_cents']);

        assertSame('not_found', $service->update('00000000-0000-4000-8000-000000000000', clientData())->code());
    } finally {
        clientTestTeardown();
    }
});

it('contrato: grava no disco, troca apaga o antigo, remover limpa as colunas e excluir apaga o arquivo', function (): void {
    [$service, , $root] = clientTestSetup();

    try {
        $uuid = $service->create(clientData(['email' => null]), fakeUpload(base64_decode(TEST_PNG_BASE64), 'contrato assinado.png'))->data()['uuid'];
        $first = $service->find($uuid);
        assertSame('local', $first['contract_disk']);
        assertSame('image/png', $first['contract_mime']);
        assertSame('contrato assinado.png', $first['contract_name']);
        assertTrue(is_file($root . '/' . $first['contract_path']));
        assertSame('contrato assinado.png', $service->contract($uuid)->downloadName);

        $service->update($uuid, clientData(), fakeUpload(base64_decode(TEST_PNG_BASE64), 'novo.png'));
        $second = $service->find($uuid);
        assertFalse(is_file($root . '/' . $first['contract_path']), 'contrato antigo apagado depois do commit');
        assertTrue(is_file($root . '/' . $second['contract_path']));

        $service->update($uuid, clientData());
        assertSame($second['contract_path'], $service->find($uuid)['contract_path'], 'sem arquivo novo, mantem o atual');

        $service->update($uuid, clientData(), null, true);
        assertSame(null, $service->find($uuid)['contract_path']);
        assertFalse(is_file($root . '/' . $second['contract_path']));
        assertSame(null, $service->contract($uuid));

        $service->update($uuid, clientData(), fakeUpload(base64_decode(TEST_PNG_BASE64), 'x.png'));
        $third = $service->find($uuid)['contract_path'];
        assertTrue($service->delete($uuid)->isOk());
        assertFalse(is_file($root . '/' . $third));
        assertSame(null, $service->find($uuid));
    } finally {
        clientTestTeardown();
    }
});

it('contrato de tipo errado volta como contract_invalid e nao grava o cliente', function (): void {
    [$service, $db] = clientTestSetup();

    try {
        $result = $service->create(clientData(), fakeUpload('<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'x.png'));
        assertSame('contract_invalid', $result->code());
        assertSame('O contrato precisa ser PDF, JPG ou PNG.', $result->message());
        assertSame(0, (int) $db->fetch('SELECT COUNT(*) AS n FROM clients')['n']);
    } finally {
        clientTestTeardown();
    }
});

it('listagem: busca textual (sem acento), por pedaco do CPF/CNPJ sem pontuacao e filtro por tipo', function (): void {
    [$service] = clientTestSetup();

    try {
        $service->create(clientData(['email' => null]));
        $service->create(clientData(['person_type' => 'pj', 'name' => 'Padaria Pão Quente', 'document' => '12.ABC.345/01DE-35', 'email' => null, 'notes' => 'entrega às terças']));
        $service->create(clientData(['name' => 'Bruno Costa', 'document' => '111.444.777-35', 'email' => 'bruno@exemplo.com', 'notes' => null]));
        Queue::reset();

        assertSame(['Padaria Pão Quente'], clientNames($service, ['q' => 'pao']));
        assertSame(['Padaria Pão Quente'], clientNames($service, ['q' => 'terças']));
        assertSame(['Bruno Costa'], clientNames($service, ['q' => '11144477']));
        assertSame(['Ana Souza'], clientNames($service, ['q' => '529.982']));
        assertSame(['Padaria Pão Quente'], clientNames($service, [], 'pj'));
        assertSame(['Ana Souza', 'Bruno Costa'], clientNames($service, [], 'pf'));
        assertSame(['Padaria Pão Quente', 'Bruno Costa', 'Ana Souza'], clientNames($service, ['sort' => 'name', 'dir' => 'desc']));
    } finally {
        clientTestTeardown();
    }
});

it('totais vem do cache e sao esquecidos depois de cada escrita', function (): void {
    [$service] = clientTestSetup();

    try {
        assertSame(0, $service->totals()['total']);
        Cache::put(ClientService::TOTALS_CACHE_KEY, ['total' => 99, 'people' => 0, 'companies' => 0, 'credit_cents' => 0], 600);
        assertSame(99, $service->totals()['total'], 'leitura pelo cache');

        $uuid = $service->create(clientData(['email' => null]))->data()['uuid'];
        $totals = $service->totals();
        assertSame(1, $totals['total']);
        assertSame(1, $totals['people']);
        assertSame(150000, $totals['credit_cents']);

        $service->delete($uuid);
        assertSame(0, $service->totals()['total']);
    } finally {
        clientTestTeardown();
    }
});

it('exportRows usa os filtros da listagem e entrega texto pronto e valores tipados', function (): void {
    [$service] = clientTestSetup();

    try {
        $service->create(clientData(['email' => null]));
        $service->create(clientData(['person_type' => 'pj', 'name' => 'ACME', 'document' => '12.ABC.345/01DE-35', 'email' => null, 'credit_limit_cents' => 5]));

        $export = $service->exportRows('', 'pj');
        assertSame(7, count($export['header']));
        assertSame(1, count($export['rows']));
        assertSame(['ACME', 'Pessoa jurídica', '12.ABC.345/01DE-35', '', '(11) 98765-4321'], array_slice($export['rows'][0], 0, 5));
        assertSame('R$ 0,05', $export['rows'][0][5]);
        assertSame(0.05, $export['raw'][0][5]);
        assertSame(2, count($service->exportRows('')['rows']));
    } finally {
        clientTestTeardown();
    }
});
