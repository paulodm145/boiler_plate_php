# Suporte a PostgreSQL e conexões com nome (design)

Data: 2026-11-30. Branch: `feature/suporte-postgres`. Fora do roteiro das 7 fases.

## Intenção

O boilerplate nasceu só para MySQL. A partir daqui:
- **cada projeto escolhe no instalador** se a conexão principal é MySQL ou PostgreSQL;
- o código pode **usar mais de uma conexão ao mesmo tempo**, por exemplo um banco legado em Postgres ao lado do MySQL do app.

O modelo é o do Laravel: um arquivo de configuração com as conexões por apelido, lidas do `.env`, e models e repositórios dizendo qual conexão usam.

## Decisões já tomadas (dono, 2026-11-30)

- O instalador oferece MySQL ou PostgreSQL, projeto a projeto.
- **As migrations continuam em SQL puro.** Um `NNN_nome.sql` serve para os dois bancos. Quando o SQL diverge, a migration vira `NNN_nome.mysql.sql` + `NNN_nome.pgsql.sql`, e o Migrator roda o do driver da conexão principal. *(O caminho 1 foi o recomendado, e o dono confirmou o SQL puro.)*
- **Conexões com nome em `config/database.php`**, um array no estilo do Laravel:
  - `default`: a conexão principal;
  - `connections`: as conexões com apelido, cada uma com seu driver e lendo seus dados do `.env` pelo próprio prefixo.
- O `Database` recebe o nome da conexão. Sem nome, usa a `default`. Sem `default`, usa a primeira do array.
- **Os models declaram a conexão** (`protected $connection = 'pgsql'`).
- **As migrations rodam só na conexão principal** por enquanto. As conexões extras são bancos que já existem.
- **A suíte de testes não roda sempre nos dois bancos.** Ela roda na conexão de teste configurada (MySQL por padrão). O PostgreSQL entra numa rodada completa **só durante esta implantação**, para provar o suporte. Nenhum teste é duplicado por banco.

## Objetivos

1. **`config/database.php`** devolve:
   ```php
   return [
       'default' => Env::get('DB_CONNECTION', 'mysql'),
       'connections' => [
           'mysql' => ['driver' => 'mysql', 'host' => Env::get('DB_HOST', '127.0.0.1'), 'port' => Env::get('DB_PORT', '3306'),
                       'database' => Env::get('DB_DATABASE', 'app'), 'username' => ..., 'password' => ..., 'charset' => 'utf8mb4'],
           'pgsql' => ['driver' => 'pgsql', 'host' => Env::get('DB_HOST', '127.0.0.1'), 'port' => Env::get('DB_PORT', '5432'),
                       'database' => ..., 'username' => ..., 'password' => ..., 'schema' => Env::get('DB_SCHEMA', 'public')],
           // Conexao extra: copie um bloco, de um apelido e um prefixo proprio no .env, ex.:
           // 'legado' => ['driver' => 'pgsql', 'host' => Env::get('LEGADO_DB_HOST'), ...],
       ],
   ];
   ```
   - A conexão principal usa sempre as variáveis `DB_*`, as que o instalador grava. Os blocos `mysql` e `pgsql` leem as mesmas `DB_*`, e o `DB_CONNECTION` escolhe qual vale.
   - Uma conexão extra usa o prefixo `<APELIDO>_DB_*`.
   - O arquivo fica em `config/`, na raiz, já negado pela web: o `.htaccess` da raiz recebe `config` na lista.
2. **`Database` como registro de conexões:**
   - `Database::connection(?string $name = null): Database` é compartilhada por nome na requisição. Sem nome, devolve a `default`; se a `default` estiver vazia ou não existir no array, devolve a primeira conexão do array;
   - `Database::shared()` continua existindo, como `connection()`;
   - `new Database(?PDO $pdo = null, ?string $driver = null)` continua para os testes;
   - `driver(): string` devolve `mysql` ou `pgsql`, e `dialect(): Dialect` devolve o dialeto.
   
   Driver desconhecido ou conexão inexistente lança uma exceção com uma mensagem clara.
3. **Dialeto por driver** (`App\Database\Dialect\MySqlDialect` e `PostgresDialect`), para o SQL que muda e é usado pelo core:
   - `upsert(string $table, array $values, array $uniqueBy, array $updateColumns): array{sql, params}`: `ON DUPLICATE KEY UPDATE` × `ON CONFLICT (...) DO UPDATE SET ... = EXCLUDED....`;
   - `utcNow(): string`: `UTC_TIMESTAMP()` × `(now() AT TIME ZONE 'utc')`;
   - `like(): string`: `LIKE` × `ILIKE`, para a busca sem diferenciar maiúsculas nos dois bancos;
   - `quoteIdentifier(string $name): string`;
   - `listTables(): string` e `dropTable(string $table): string`, usados pelos testes e pelo instalador.
4. **Código do core que hoje é MySQL** passa a usar o dialeto:
   - `SettingRepository` e `PasswordResetRepository` (upsert);
   - `RateLimiter` (upsert com a regra "expirou → recomeça em 1" e `UTC_TIMESTAMP`), com o SQL de cada driver no dialeto ou um método próprio;
   - `UserRepository::paginate` (busca com `like()`);
   - `QueryBuilder` (o operador `LIKE` vira `ILIKE` no Postgres, para ter o mesmo comportamento do MySQL);
   - `Model` (a conexão vem da propriedade `$connection`, com o `lastInsertId` funcionando nos dois);
   - `Validator` (`unique`/`exists` na conexão principal, e `unique:legado.tabela,coluna` para usar outra, como no Laravel);
   - `Migrator` (a tabela `migrations` com o DDL de cada driver e a escolha entre `.sql`, `.mysql.sql` e `.pgsql.sql`).
5. **Repositórios:** `?Database $database = null` continua, e passa a aceitar também `string $connection`, ou o repositório declara `protected string $connection = 'legado'`. *(Decisão do Claude, para escolher a conexão sem DI.)*
6. **Migrations atuais:** as 5 viram pares `.mysql.sql`/`.pgsql.sql`, com o mesmo schema. No Postgres:
   - `GENERATED BY DEFAULT AS IDENTITY` no lugar de `AUTO_INCREMENT`;
   - `TIMESTAMP(0)` para não voltar fração de segundo;
   - trigger ou nada no `updated_at`: o `ON UPDATE CURRENT_TIMESTAMP` some, e o repositório grava o `updated_at` onde importa;
   - sem `ENGINE`, `CHARSET` nem `UNSIGNED`.
   
   **Instalações MySQL existentes não mudam:** o Migrator registra pelo nome lógico (`001_create_users_table.sql`), então a migration já rodada não roda de novo com outro nome de arquivo.
7. **Instalador:**
   - seleção de banco (MySQL ou PostgreSQL), com a porta padrão de cada um, que muda ao trocar a seleção;
   - testa a conexão pelo driver escolhido e grava `DB_CONNECTION=mysql|pgsql`;
   - o texto passa a dizer "MySQL ou PostgreSQL";
   - requisitos: `pdo_mysql` **ou** `pdo_pgsql` (pelo menos um, fatal), com a outra extensão listada como opcional.
8. **Ambiente de dev:**
   - o Dockerfile instala `pdo_pgsql` (`libpq-dev`) e o cliente do Postgres;
   - o docker-compose ganha um serviço `pgsql` (postgres:16), num perfil `pgsql` (`docker compose --profile pgsql up`), na porta 5434 do host, para não subir sempre;
   - o CLAUDE.md documenta como instalar o app em Postgres no dev.
9. **Testes:**
   - o `testDatabase()` respeita `TEST_DB_CONNECTION` (padrão `mysql`) e limpa as tabelas pelo dialeto;
   - **para a rodada única em Postgres**, um tradutor só de teste converte o DDL das fixtures (que hoje é MySQL) para Postgres, sem reescrever as 15 fixtures;
   - testes novos cobrem o registro de conexões, os dois dialetos (SQL gerado), o Migrator escolhendo o arquivo por driver, a seleção do instalador e o `unique` com conexão nomeada;
   - **rodada completa em Postgres uma vez**, com o resultado registrado no PR.

## Não-objetivos

- Rodar a suíte nos dois bancos sempre, em CI ou de rotina.
- Migrations em conexões extras.
- SQLite, SQL Server ou outro banco.
- Construtor de schema em PHP.
- Migrar os dados de uma instalação MySQL para Postgres.

## Anti-objetivos

- Instalação MySQL existente que quebra ou reroda migrations depois da atualização.
- Repositório do core com SQL que só funciona num dos bancos.
- Senha de conexão extra na tela ou no log (o `Logger` já oculta chaves com `password`).

## Gotchas para o CLAUDE.md

Ao escrever SQL do projeto:
- Postgres diferencia maiúsculas no `LIKE`: use `$db->dialect()->like()`;
- não há `ON DUPLICATE KEY`: use `dialect()->upsert()`;
- `GROUP_CONCAT` × `STRING_AGG`;
- booleano no Postgres volta `true`/`false` e no MySQL `0`/`1`;
- nome de coluna reservado precisa de `quoteIdentifier`;
- `TIMESTAMP(0)` no Postgres.

## Decisões do Claude (confira ao ler)

- A conexão principal usa sempre `DB_*`, e as extras usam `<APELIDO>_DB_*`.
- O `LIKE` do QueryBuilder vira `ILIKE` no Postgres, para os dois bancos se comportarem igual.
- Repositório escolhe a conexão por propriedade ou por argumento do construtor.
- O Migrator registra pelo nome lógico, para as instalações MySQL atuais não rodarem as migrations de novo.
- O serviço Postgres do docker-compose fica num perfil e só sobe quando pedido.
- As fixtures de teste não são reescritas: um tradutor de DDL só de teste atende a rodada única em Postgres.
