# Suporte a PostgreSQL e conexões com nome, plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** cada projeto escolhe MySQL ou PostgreSQL no instalador, e o código pode usar mais de uma conexão com nome ao mesmo tempo (`config/database.php`, no estilo do Laravel).

**Architecture:**
- `config/database.php` declara as conexões.
- `App\Database\Database` vira também o registro de conexões por nome (`Database::connection('legado')`). A criação do PDO fica em `Connector`, e `Drivers` é a fonte única dos drivers suportados.
- O SQL que muda entre os bancos fica em `App\Database\Dialect\{MySqlDialect, PostgresDialect}`.
- O core (repositórios, `RateLimiter`, `Model`/`QueryBuilder`, `Validator`, `Migrator`) passa a pedir o SQL ao dialeto.
- As migrations continuam em SQL puro, com pares `.mysql.sql`/`.pgsql.sql` quando o SQL diverge.

**Tech Stack:** PHP 8.2, PDO (`pdo_mysql`, `pdo_pgsql`), MySQL 8, PostgreSQL 16 (mínimo 13, por causa do `gen_random_uuid()`), Docker Compose com perfis.

**Spec:** `docs/superpowers/specs/2026-11-30-suporte-postgres-design.md`

## Global Constraints

- PHP 8.2. Sem Composer e sem dependência nova. Sintaxe: `docker run --rm -v "$(pwd):/app" -w /app php:8.2-cli php -l <arquivo>`.
- Identificadores sempre em ASCII, de preferência em inglês. Acento só em texto para o usuário.
- **Instalação MySQL existente não muda:** nenhuma migration já registrada volta a ficar pendente, e o schema MySQL continua byte a byte o mesmo (os arquivos só mudam de nome).
- A conexão principal lê `DB_*`, e o `DB_CONNECTION` escolhe o bloco (`mysql` ou `pgsql`). Uma conexão extra lê `<APELIDO>_DB_*`.
- Prepares nativos (`ATTR_EMULATE_PREPARES => false`) nos dois drivers: um placeholder por ocorrência e `LIMIT`/`OFFSET` dentro da string.
- Senha de conexão nunca aparece em mensagem de exceção, na tela ou no log.
- A suíte roda no MySQL por padrão. A rodada em Postgres acontece uma única vez, na Task 9.
- Nunca rodar duas suítes ao mesmo tempo no mesmo banco de teste.
- Commits atômicos e semânticos, com o verbo no infinitivo, terminando com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Decisões deste plano (além das do design)

- **O nome da migration registrada é o lógico, `NNN_nome.sql`,** que é exatamente o que a tabela `migrations` já guarda hoje (`001_create_users_table.sql`). O design fala em nome-base, e é a mesma ideia: o sufixo do driver (`.mysql`/`.pgsql`) nunca entra no registro.
- **O `Database::connection(): PDO` de instância vira `pdo(): PDO`.** O PHP não aceita um método estático e um de instância com o mesmo nome, e o design reserva o `Database::connection($nome)` estático.
- **No `Model`, o `private static $connection` vira `$forcedConnection`.** O nome `$connection` passa a ser a propriedade de instância que cada model declara. O `Model::setConnection()` continua forçando uma conexão para todos os models, que é o que os testes usam.
- **Comparação de e-mail sem diferenciar maiúsculas nos dois bancos.** O dialeto ganha `lowerEquals()`, usado pelo `findByEmail` e pelas regras `unique`/`exists`. Na migration Postgres de `users`, entra um índice único em `LOWER(email)`.
- **A sessão Postgres roda em UTC** (`SET TIME ZONE 'UTC'` no `Connector`), igual ao container MySQL, para `CURRENT_TIMESTAMP` gravar o mesmo instante nos dois.
- **O `RateLimiter` tem um SQL próprio por driver,** com `CASE` no lugar de `IF`, e não usa o `upsert()` genérico, porque a regra "expirou → recomeça em 1" não cabe num `SET coluna = novo valor`.

## Review Focus

1. **Instalação MySQL já em produção que recebe esta versão por FTP:** a tabela `migrations` tem `001_create_users_table.sql` e o arquivo agora se chama `001_create_users_table.mysql.sql`. Nada pode ficar pendente. Teste na Task 4.
2. **Login com o e-mail em outra caixa (`Ana@X.com` × `ana@x.com`) no Postgres:** precisa achar o usuário, como já acha no MySQL. Pelo mesmo motivo, o `unique:users,email` precisa barrar o duplicado. Testes nas Tasks 2, 5 e 7.
3. **`DB_CONNECTION=pgsql` num servidor sem `pdo_pgsql`, ou apelido de conexão errado:** a mensagem precisa dizer o que falta, sem um `could not find driver` cru e sem a senha. Teste na Task 1.
4. **Formulário do instalador adulterado com `DB_CONNECTION=sqlite`:** recusado com uma mensagem, sem gravar o `.env`. Teste na Task 8.
5. **Migration que só existe como `.pgsql.sql` numa instalação MySQL:** não fica pendente para sempre e não quebra o polling do `/admin/atualizar`. Teste na Task 4.

---

### Task 1: registro de conexões, `config/database.php` e `Connector`

**Files:**
- Create: `config/database.php` (conteúdo do item 1 do design, com o bloco `legado` comentado como exemplo de `<APELIDO>_DB_*`), `config/.htaccess` (`Require all denied`, igual a `lib/.htaccess`), `app/Database/Drivers.php`, `app/Database/Connector.php`
- Modify: `app/Database/Database.php`, `.htaccess:18` (incluir `config` na lista negada), `app/Core/Migrator.php` (`->connection()->exec` → `->pdo()->exec`), todos os `->connection()->exec` e o `RateLimiter::connection()->connection()` em `scripts/tests/*` (→ `->pdo()`)
- Test: `scripts/tests/database_test.php`

**Interfaces:**
- Produces:
  - `Drivers::SUPPORTED`: `['mysql' => ['label' => 'MySQL', 'port' => '3306', 'extension' => 'pdo_mysql'], 'pgsql' => ['label' => 'PostgreSQL', 'port' => '5432', 'extension' => 'pdo_pgsql']]`
  - `Drivers::isSupported(string $driver): bool`
  - `Connector::dsn(array $config): string`, onde `$config` tem `driver`, `host`, `port`, `database` e, conforme o driver, `charset`/`schema`
  - `Connector::connect(array $config): PDO`
  - `Database::connection(?string $name = null): Database`, `Database::shared(): Database` (mesmo que `connection()`), `Database::setConnection(string $name, Database $db): void` (para os testes), `Database::reset(): void` (limpa o registro e a configuração lida), `Database::useConfig(?array $config): void` (para os testes; `null` volta a ler `config/database.php`)
  - De instância: `__construct(?PDO $pdo = null, ?string $driver = null)`, `pdo(): PDO`, `driver(): string` (sem `$driver`, vem de `PDO::ATTR_DRIVER_NAME`) e `dialect(): Dialect` (escrito na Task 2)

- [ ] **Step 1: Write the failing tests** em `scripts/tests/database_test.php`. Todos usam `Database::useConfig([...])` e terminam com `Database::useConfig(null); Database::reset();`.
  - `it('connection() sem nome devolve a default e a mesma instancia')`: config com `default => 'a'` e a conexão `a` registrada via `setConnection('a', testDatabase())`; `assertTrue(Database::connection() === Database::connection('a'))`.
  - `it('default vazia ou inexistente cai na primeira conexao do array')`: `default => ''` e depois `default => 'nao_existe'`, com as conexões `x` e `y` → `connection() === connection('x')`.
  - `it('conexao inexistente lanca excecao com o nome')`: `Database::connection('legado')`, com a mensagem contendo `legado` e `config/database.php`.
  - `it('driver desconhecido lanca excecao clara')`: `Connector::connect(['driver' => 'sqlite', ...])`, com a mensagem contendo `sqlite` e `mysql ou pgsql`.
  - `it('falha de conexao nao vaza a senha')`: `Connector::connect` com host `127.0.0.1`, porta `1` e senha `S3nh@-Secreta`; a mensagem da exceção não contém `S3nh@-Secreta`.
  - `it('dsn do mysql e do pgsql')`: `assertSame('mysql:host=h;port=3306;dbname=d;charset=utf8mb4', Connector::dsn([...mysql]))` e `assertSame('pgsql:host=h;port=5432;dbname=d', Connector::dsn([...pgsql]))`.
  - `it('driver() vem do PDO quando nao informado')`: `assertSame(getenv('TEST_DB_CONNECTION') ?: 'mysql', testDatabase()->driver())`.
  - Mantém o teste atual do `shared()`.

- [ ] **Step 2: Run and verify they fail.** Run: `docker compose exec app php scripts/test_install.php`. Expected: falha com `Call to undefined method ...useConfig`.

- [ ] **Step 3: Implement `Drivers`, `Connector` e o registro no `Database`.**
  - `Connector::connect` confere `Drivers::isSupported`. Se a extensão não estiver carregada, lança `PDOException('Extensao <ext> nao esta habilitada no PHP; necessaria para o driver <driver>.')`.
  - Abre o PDO com as opções de hoje (`ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES false`). No `pgsql`, roda em seguida `SET TIME ZONE 'UTC'`, `SET client_encoding TO 'UTF8'` e, se houver `schema`, `SET search_path TO <schema com quoteIdentifier>`.
  - Uma falha de conexão é relançada como `PDOException('Falha ao conectar no banco (<driver>): ' . $mensagemOriginal)`, sem o DSN, e com a senha removida por `str_replace` por garantia.
  - `Database` carrega `config/database.php` (via `dirname(__DIR__, 2)`) uma vez por processo, de forma preguiçosa.

- [ ] **Step 4: Run and verify they pass.** Same command. Expected: `0 falhas`.

- [ ] **Step 5: Commit.** `feat(database): adicionar conexoes com nome em config/database.php`

---

### Task 2: dialetos MySQL e PostgreSQL

**Files:**
- Create: `app/Database/Dialect/Dialect.php` (interface), `app/Database/Dialect/MySqlDialect.php`, `app/Database/Dialect/PostgresDialect.php`
- Modify: `app/Database/Database.php` (`dialect()`: `match ($this->driver())`)
- Test: `scripts/tests/dialect_test.php` (registrar no `scripts/test_install.php`)

**Interfaces:**
- Produces (interface `Dialect`):
  - `upsert(string $table, array $values, array $uniqueBy, array $updateColumns): array` → `['sql' => string, 'params' => array]`. `$values` é `coluna => valor`, e os params voltam com as chaves iguais às colunas.
  - `utcNow(): string`, `like(): string`, `quoteIdentifier(string $name): string`
  - `lowerEquals(string $column, string $placeholder): string`, onde `$placeholder` vem sem os dois-pontos
  - `listTables(): string` (SQL que devolve uma coluna com os nomes) e `dropTable(string $table): string`
  - Tabela, coluna e `uniqueBy` passam pela mesma checagem `^[a-z_][a-z0-9_]*$` do `Validator`. Fora disso, `InvalidArgumentException`.

- [ ] **Step 1: Write the failing tests** (só SQL gerado, sem banco):
  - `upsert('settings', ['setting_key' => 'k', 'setting_value' => 'v'], ['setting_key'], ['setting_value'])`:
    - MySQL: `'INSERT INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'`;
    - Postgres: `'INSERT INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value) ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value'`;
    - os dois com `params === ['setting_key' => 'k', 'setting_value' => 'v']`.
  - `utcNow()`: `'UTC_TIMESTAMP()'` × `"(now() AT TIME ZONE 'utc')"`. `like()`: `'LIKE'` × `'ILIKE'`.
  - `quoteIdentifier('a`b')` → ``'`a``b`'``; `quoteIdentifier('a"b')` → `'"a""b"'`.
  - `lowerEquals('email', 'email')`: `'email = :email'` × `'LOWER(email::text) = LOWER(:email)'`.
  - `dropTable('t')`: ``'DROP TABLE IF EXISTS `t`'`` × `'DROP TABLE IF EXISTS "t" CASCADE'`. `listTables()`: `'SHOW TABLES'` × `'SELECT tablename FROM pg_tables WHERE schemaname = current_schema()'`.
  - `upsert('settings; DROP', ...)` → `assertThrows`.
  - `(new Database($pdoDoTeste))->dialect()` é instância do dialeto do driver de teste.

- [ ] **Step 2: Run and verify they fail.** Expected: `Class "App\Database\Dialect\MySqlDialect" not found`.

- [ ] **Step 3: Implement as três classes** com as strings exatas dos testes.

- [ ] **Step 4: Run and verify they pass.**

- [ ] **Step 5: Commit.** `feat(database): adicionar dialetos MySQL e PostgreSQL`

---

### Task 3: Postgres no ambiente de dev e na suíte de testes

**Files:**
- Modify: `docker/php/Dockerfile` (`libpq-dev` e `postgresql-client` no apt, `pdo_pgsql` no `docker-php-ext-install`; o comentário do topo passa a dizer "MySQL ou PostgreSQL"), `docker-compose.yml`, `scripts/test_install.php`, as fixtures em `scripts/tests/*` que fazem `->pdo()->exec(` com DDL ou `INSERT`
- Create: `docker/pgsql/init.sql` (`CREATE DATABASE app_test;`), `scripts/tests/support/mysql_to_pgsql.php`
- Test: `scripts/tests/mysql_to_pgsql_test.php` (registrar no runner)

**Interfaces:**
- Consumes: `Database::__construct(PDO, ?string)`, `Database::driver()`, `Database::dialect()->listTables()/dropTable()`, `Connector::connect()` (Tasks 1 e 2)
- Produces:
  - `testDatabase(): Database`, que respeita `TEST_DB_CONNECTION` (`mysql` padrão ou `pgsql`) e `TEST_DB_HOST`/`TEST_DB_PORT`/`TEST_DB_USERNAME`/`TEST_DB_PASSWORD`, todas com `DB_*` como reserva;
  - `fixtureExec(Database $db, string $mysqlSql): void`, que traduz o SQL quando o driver é `pgsql` e executa via `pdo()->exec`;
  - `mysqlToPgsql(string $sql): string`.

- [ ] **Step 1: docker-compose.**
  - Serviço `pgsql`: `image: postgres:16`, `profiles: ["pgsql"]`, `container_name: prb_admin_php_pgsql`, `POSTGRES_DB: app`, `POSTGRES_USER: user`, `POSTGRES_PASSWORD: password`, porta `"5434:5432"`, volume `prb_admin_php_pgsql_data`, `./docker/pgsql/init.sql:/docker-entrypoint-initdb.d/init.sql:ro`, healthcheck `pg_isready -U user` e a mesma rede.
  - O `app` **não** depende dele.
  - Verificação: `docker compose --profile pgsql up -d --build` e `docker compose exec app php -m | grep pdo_pgsql`, que deve imprimir `pdo_pgsql`.

- [ ] **Step 2: Write the failing translator tests** em `mysql_to_pgsql_test.php`:
  - `'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY'` → `'id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY'`;
  - `'n INT UNSIGNED NOT NULL'` → `'n INT NOT NULL'`;
  - `'a TINYINT(1) NOT NULL DEFAULT 0'` → `'a SMALLINT NOT NULL DEFAULT 0'`;
  - `'c DATETIME NULL'` → `'c TIMESTAMP(0) NULL'`;
  - `'u TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'` → `'u TIMESTAMP(0) DEFAULT CURRENT_TIMESTAMP'`;
  - `"CREATE TABLE t (id INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"` → `'CREATE TABLE t (id INT)'`;
  - `'UNIQUE KEY t_a_unique (a, b)'` → `'CONSTRAINT t_a_unique UNIQUE (a, b)'`;
  - crases viram aspas duplas;
  - um `INSERT` sem nada disso volta igual.

- [ ] **Step 3: Run and verify they fail.** Expected: `Call to undefined function mysqlToPgsql()`.

- [ ] **Step 4: Implement** `mysqlToPgsql` (regex, na ordem dos testes), `fixtureExec` e o novo `testDatabase()`.
  - A trava de segurança contra `app`/`db`/`DB_DATABASE` continua.
  - A limpeza de tabelas usa `listTables()`/`dropTable()`. No MySQL, ela continua entre `SET FOREIGN_KEY_CHECKS = 0/1`.
  - Troque cada `$x->pdo()->exec(` das fixtures por `fixtureExec($x, `. O texto do DDL não muda.

- [ ] **Step 5: Run the full suite on MySQL.** Run: `docker compose exec app php scripts/test_install.php`. Expected: `0 falhas`.

- [ ] **Step 6: Commit.** `chore(dev): adicionar PostgreSQL ao ambiente e a suite de testes`

---

### Task 4: Migrator por driver e migrations em pares

**Files:**
- Modify: `app/Core/Migrator.php`
- Rename (`git mv`, sem mudar o conteúdo): `database/migrations/00N_*.sql` → `00N_*.mysql.sql`, os cinco
- Create: `database/migrations/00N_*.pgsql.sql`, os cinco
- Test: `scripts/tests/migrator_test.php`

**Interfaces:**
- Consumes: `Database::driver()`, `Database::pdo()`
- Produces: `pending(): array` e `runOne(string $name)` trabalham com **nomes lógicos** (`NNN_nome.sql`). A API pública não muda.

- [ ] **Step 1: Write the failing tests.** `$d` é `testDatabase()->driver()`, e `$other` é o outro driver.
  - `it('par .mysql.sql/.pgsql.sql aparece uma vez com o nome logico')`: arquivos `001_a.mysql.sql` e `001_a.pgsql.sql` → `pending() === ['001_a.sql']`.
  - `it('runOne roda o arquivo do driver da conexao')`: `001_a.$d.sql` cria a tabela `from_driver`, e `001_a.$other.sql` cria `from_other`. Depois de `runOne('001_a.sql')`, `from_driver` existe e `from_other` não (confira com `listTables()`).
  - `it('arquivo do driver vence o .sql comum')`: com `001_a.sql` e `001_a.$d.sql`, roda o do driver.
  - `it('migration ja registrada com o nome antigo nao volta como pendente')`: registra `001_a.sql` na tabela `migrations`, e o arquivo agora é `001_a.$d.sql` → `pending() === []`.
  - `it('migration so do outro driver nao fica pendente')`: só `002_b.$other.sql` → `pending() === []`, e `runNextPending()['done'] === true`.
  - `it('runOne recusa nome com sufixo de driver')`: `runOne('001_a.mysql.sql')['status'] === 'error'`.
  - Os testes atuais, só com `.sql`, continuam passando sem mudança.

- [ ] **Step 2: Run and verify they fail.**

- [ ] **Step 3: Implement.**
  - Um mapa privado `nome lógico => caminho` para o driver atual. Os arquivos `X.<driver>.sql` vencem `X.sql`, e os do outro driver ficam de fora.
  - Um nome lógico termina em `.sql` e não termina em `.mysql.sql`/`.pgsql.sql`.
  - `ensureMigrationsTable()`, com `match` no driver:
    - MySQL: o DDL de hoje;
    - Postgres: `CREATE TABLE IF NOT EXISTS migrations (id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, migration VARCHAR(255) NOT NULL UNIQUE, executed_at TIMESTAMP(0) DEFAULT CURRENT_TIMESTAMP)`.

- [ ] **Step 4: Escreva os cinco `.pgsql.sql`,** com o mesmo schema dos `.mysql.sql`:
  - `GENERATED BY DEFAULT AS IDENTITY`, `TIMESTAMP(0)` no lugar de `TIMESTAMP`/`DATETIME` e sem `ON UPDATE`, `ENGINE`, `CHARSET` nem `UNSIGNED`;
  - `001`: também `CREATE UNIQUE INDEX users_email_lower_unique ON users (LOWER(email));`;
  - `003`: `ALTER TABLE users ADD COLUMN uuid CHAR(36) NULL; UPDATE users SET uuid = gen_random_uuid()::text WHERE uuid IS NULL; ALTER TABLE users ALTER COLUMN uuid SET NOT NULL; ALTER TABLE users ADD CONSTRAINT users_uuid_unique UNIQUE (uuid);`.

- [ ] **Step 5: Run the migrator tests and the real migrations on both banks.**
  - `docker compose exec app php scripts/test_install.php` → `0 falhas`.
  - Os cinco `.pgsql.sql`, em ordem, num banco Postgres limpo: `docker compose exec -T pgsql psql -U user -d postgres -c 'DROP DATABASE IF EXISTS mig_check' -c 'CREATE DATABASE mig_check'` e depois `cat database/migrations/*.pgsql.sql | docker compose exec -T pgsql psql -U user -d mig_check -v ON_ERROR_STOP=1`. Esperado: nenhum `ERROR`. Depois, `DROP DATABASE mig_check`.

- [ ] **Step 6: Commit.** `feat(migrations): escolher o arquivo de migration pelo driver da conexao`

---

### Task 5: repositórios do core e `RateLimiter` pelo dialeto

**Files:**
- Create: `app/Repositories/Repository.php` (abstrata)
- Modify: `app/Repositories/SettingRepository.php`, `PasswordResetRepository.php`, `UserRepository.php`, `app/Core/RateLimiter.php`
- Test: `scripts/tests/setting_repository_test.php`, `password_reset_repository_test.php`, `user_password_test.php`, `rate_limiter_test.php`

**Interfaces:**
- Consumes: `Database::connection(?string)`, `Database::setConnection()`, `Dialect::upsert/utcNow/like/lowerEquals`
- Produces: `abstract class Repository { protected ?string $connection = null; protected Database $database; public function __construct(Database|string|null $database = null) }`. Com uma `Database`, usa ela; com uma string, usa `Database::connection($string)`; com `null`, usa `Database::connection($this->connection)`. Os três repositórios estendem essa classe e perdem o construtor próprio.

- [ ] **Step 1: Write the failing tests.**
  - `it('repositorio aceita o nome da conexao')`: `Database::setConnection('t', $db)`; `new SettingRepository('t')` lê o que foi gravado em `$db`. Reset no fim.
  - `it('repositorio usa a conexao declarada na propriedade')`: classe anônima `extends Repository` com `protected ?string $connection = 't'` e um método que devolve `$this->database`, que deve ser `=== $db`.
  - `it('findByEmail ignora maiusculas')`: grava `ana@x.com` e confere que `findByEmail('Ana@X.com')['email'] === 'ana@x.com'`.
  - `it('paginate busca sem diferenciar maiusculas')`: usuário `Ana Souza`; `ListQuery` com `q=ana` → `total === 1`.
  - Os testes atuais do upsert do settings, do password reset (gravar duas vezes o mesmo e-mail) e do `RateLimiter` (expirou → recomeça em 1, soma em sequência) continuam e são a prova de cada SQL.

- [ ] **Step 2: Run and verify they fail.**

- [ ] **Step 3: Implement.**
  - `SettingRepository::set` e `PasswordResetRepository::create` usam `dialect()->upsert()`. No password reset, `uniqueBy` é `['email']`, e `updateColumns` é `['token_hash', 'expires_at', 'created_at']`.
  - `findByToken` e todo `UTC_TIMESTAMP()` do `RateLimiter` usam `dialect()->utcNow()`.
  - `UserRepository::paginate` usa `like()`, e `findByEmail` usa `lowerEquals('email', 'email')`.
  - `RateLimiter::hit` tem um método privado `hitSql(string $driver): string`.
    - O SQL MySQL é o de hoje, com `CASE WHEN expires_at < UTC_TIMESTAMP() THEN ... ELSE ... END` no lugar de `IF`.
    - O SQL Postgres é `ON CONFLICT (rate_key) DO UPDATE SET attempts = CASE WHEN rate_limits.expires_at < (now() AT TIME ZONE 'utc') THEN 1 ELSE rate_limits.attempts + 1 END, expires_at = CASE WHEN rate_limits.expires_at < (now() AT TIME ZONE 'utc') THEN EXCLUDED.expires_at ELSE rate_limits.expires_at END`, com os params `key` e `expiry`.
    - Atualize o comentário sobre o lock de linha para falar dos dois bancos.

- [ ] **Step 4: Run and verify they pass.** Full suite on MySQL. Expected: `0 falhas`.

- [ ] **Step 5: Commit.** `feat(repositories): usar o dialeto da conexao no SQL do core`

---

### Task 6: `Model` e `QueryBuilder` com conexão por model

**Files:**
- Modify: `app/Core/Model.php`, `app/Core/QueryBuilder.php`
- Test: `scripts/tests/model_test.php`, `scripts/tests/pagination_test.php`

**Interfaces:**
- Consumes: `Database::connection(?string)`, `Dialect::like()`
- Produces:
  - `protected ?string $connection = null` em `Model`;
  - `Model::connection(): Database`, que devolve `$forcedConnection` quando houver e, senão, `Database::connection(<valor padrão de $connection na classe chamada>)`. O valor vem por `ReflectionClass::getDefaultProperties()`, que funciona mesmo chamado em `Model` abstrato;
  - `Model::setConnection(Database)` sem mudança;
  - `Model::forgetConnection(): void`, que zera o `$forcedConnection` (para os testes).

- [ ] **Step 1: Write the failing tests.**
  - `it('model usa a conexao declarada em $connection')`: `Model::forgetConnection()`, `Database::setConnection('extra', $db)` e um model de teste com `protected ?string $connection = 'extra'` → `ExtraWidget::connection() === $db`. Reset no fim.
  - `it('model sem $connection usa a default')`: `Database::setConnection(<default>, $db)` → `Widget::connection() === $db`.
  - `it('where LIKE ignora maiusculas nos dois bancos')`: widget `Caneta Azul`; `Widget::query()->where('name', 'LIKE', 'caneta%')->count() === 1`.
  - `it('create devolve o id inteiro')` passa a rodar também no Postgres: `lastInsertId` via `lastval()`.

- [ ] **Step 2: Run and verify they fail.**

- [ ] **Step 3: Implement.**
  - Troque o `private static $connection` por `private static ?Database $forcedConnection`.
  - No `QueryBuilder::where`, quando o operador é `LIKE`, grave `$this->connection()->dialect()->like()` na cláusula.

- [ ] **Step 4: Run and verify they pass.**

- [ ] **Step 5: Commit.** `feat(model): declarar a conexao de cada model`

---

### Task 7: `unique`/`exists` com conexão nomeada e sem diferenciar maiúsculas

**Files:**
- Modify: `app/Validation/Validator.php` (`ruleUnique`, `ruleExists`, `db()`)
- Test: `scripts/tests/validator_test.php`

**Interfaces:**
- Consumes: `Database::connection(string)`, `Dialect::lowerEquals()`
- Produces: o primeiro parâmetro aceita `tabela` ou `conexao.tabela`, e as duas partes passam por `identifier()`. Sem prefixo, a conexão é a injetada (`setDatabase`) ou a principal. Com prefixo, é sempre `Database::connection(<prefixo>)`.

- [ ] **Step 1: Write the failing tests** (a fixture `test_users` já existe):
  - `it('unique com conexao nomeada consulta essa conexao')`: `Database::setConnection('legado', $db)`; a regra `unique:legado.test_users,email` com `ana@exemplo.com` falha, e com `nova@exemplo.com` passa. Reset no fim.
  - `it('unique ignora maiusculas')`: `ANA@exemplo.com` com `unique:test_users,email` falha.
  - `it('exists ignora maiusculas')`: `Bia@Exemplo.com` com `exists:test_users,email` passa.
  - `it('conexao invalida no prefixo e recusada')`: `unique:leg-ado.test_users,email` → `assertThrows`.

- [ ] **Step 2: Run and verify they fail.**

- [ ] **Step 3: Implement** com `lowerEquals($column, 'value')` no lugar de `$column = :value`. A comparação do `ignore` continua `<> :ignore`.

- [ ] **Step 4: Run and verify they pass.**

- [ ] **Step 5: Commit.** `feat(validation): aceitar conexao nomeada no unique e no exists`

---

### Task 8: instalador e requisitos com MySQL ou PostgreSQL

**Files:**
- Modify: `app/Core/Requirements.php`, `app/Controllers/InstallController.php`, `app/Views/install/database.php`
- Test: `scripts/tests/requirements_test.php`, `scripts/tests/install_database_test.php` (novo, registrar no runner)

**Interfaces:**
- Consumes: `Drivers::SUPPORTED`, `Drivers::isSupported()`, `Connector::connect()`, `Database::reset()`
- Produces:
  - `InstallController::databaseValues(array $posted): array` (público e estático, puro): normaliza os campos de hoje mais o `DB_CONNECTION`, com `trim` em tudo e o driver como veio;
  - `InstallController::databaseError(array $values): ?string` (público e estático): valida o driver e a porta e, se estiverem certos, tenta `Connector::connect`.

- [ ] **Step 1: Write the failing tests.**
  - `requirements_test.php`:
    - `it('exige pelo menos um driver de banco')`: o item com o rótulo `'Extensao pdo_mysql ou pdo_pgsql'` é `fatal === true` e `ok === (extension_loaded('pdo_mysql') || extension_loaded('pdo_pgsql'))`;
    - `it('lista cada driver como opcional')`: os itens `'Extensao pdo_mysql'` e `'Extensao pdo_pgsql'` (rótulo exato) com `fatal === false`. O `requirementByLabel` passa a comparar o rótulo inteiro quando receber `exact: true`.
  - `install_database_test.php`:
    - `it('recusa driver fora da lista')`: `databaseError(databaseValues(['DB_CONNECTION' => 'sqlite', 'DB_PORT' => '3306', ...]))` contém `MySQL ou PostgreSQL`;
    - `it('recusa porta com letras')`: a mensagem atual, sem mudança;
    - `it('conecta pelo driver escolhido')`: os dados do banco de teste (`TEST_DB_*`/`DB_*` e `testDatabaseName()`) → `null`;
    - `it('mensagem de falha nao contem a senha')`: porta `1` e senha `S3nh@-Secreta`.

- [ ] **Step 2: Run and verify they fail.**

- [ ] **Step 3: Implement.**
  - `Requirements`: troque o item `pdo_mysql` pelos três itens dos testes. O detalhe do item fatal diz quais drivers estão disponíveis.
  - `InstallController`:
    - `currentValues` ganha `DB_CONNECTION => 'mysql'`;
    - `postedValues` vira `databaseValues($_POST)`, e `connectionError` vira `databaseError`;
    - `envPayload` grava o `DB_CONNECTION` escolhido e só grava `DB_CHARSET=utf8mb4` no MySQL;
    - `finishDatabaseStep` chama `Database::reset()` depois do `Env::load`.
  - View:
    - texto: "Informe os dados do banco MySQL ou PostgreSQL.";
    - um `<select id="DB_CONNECTION" name="DB_CONNECTION">` com as opções de `Drivers::SUPPORTED` antes de "Servidor", com `data-default-port` em cada `<option>`;
    - no script com nonce que já existe, um `change` troca a porta para o padrão do novo driver **só se** a porta atual for o padrão do driver anterior;
    - `e()` nos campos tocados.

- [ ] **Step 4: Run and verify they pass.** Depois, de ponta a ponta:
  - `docker compose --profile pgsql up -d`;
  - apague `APP_INSTALLED` no `.env.docker` (backup antes; restaure no fim);
  - no `/install`, escolha PostgreSQL (host `pgsql`, porta `5432`, banco `app`, `user`/`password`);
  - as cinco migrations devem passar no polling, e o admin criado deve conseguir logar.
  - Repita com MySQL para confirmar que nada mudou.

- [ ] **Step 5: Commit.** `feat(install): oferecer MySQL ou PostgreSQL no instalador`

---

### Task 9: rodada completa em Postgres, documentação e PR

**Files:**
- Modify: `CLAUDE.md`; correções que a rodada exigir (no código de teste, se o problema for só do teste, ou no core, se for do core)

- [ ] **Step 1: Rodada única em Postgres.** Run:
  `docker compose exec -e TEST_DB_CONNECTION=pgsql -e TEST_DB_HOST=pgsql -e TEST_DB_PORT=5432 -e TEST_DB_USERNAME=user -e TEST_DB_PASSWORD=password --user www-data app php scripts/test_install.php`
  Expected: `0 falhas`. Corrija cada falha na camada certa. Uma falha do core volta para o teste da task dona dela, rodado de novo no MySQL.

- [ ] **Step 2: Rodada final no MySQL.** Run: `docker compose exec --user www-data app php scripts/test_install.php`. Expected: `0 falhas`. Guarde as duas contagens para o PR.

- [ ] **Step 3: `CLAUDE.md`.**
  - O que já fala só de MySQL passa a dizer "MySQL ou PostgreSQL": a seção Architecture e o `.htaccess` com `config/`.
  - Uma seção nova, "Database connections", com:
    - `config/database.php`, `DB_CONNECTION` e `<APELIDO>_DB_*`;
    - `Database::connection('x')`, o `$connection` no model e no repositório, e `unique:x.tabela,coluna`;
    - migrations `.sql` × `.mysql.sql`/`.pgsql.sql` com o nome lógico;
    - os comandos `docker compose --profile pgsql up -d`, a instalação em Postgres no dev (host `pgsql`, porta `5432`, porta `5434` no host) e a rodada de testes em Postgres.
  - Os gotchas do design no fim da seção Gotchas: `like()`, `upsert()`, `GROUP_CONCAT` × `STRING_AGG`, booleano, `quoteIdentifier`, `TIMESTAMP(0)`, e mais `lowerEquals()` para e-mail.
  - O `Database::connection()` → `pdo()` onde a documentação citar.

- [ ] **Step 4: Commit.** `docs: documentar conexoes com nome e o suporte a PostgreSQL`

- [ ] **Step 5: Fluxo git.**
  - Push da branch e PR para a `master`. O corpo do PR traz o resumo, as decisões deste plano e o resultado das duas rodadas (MySQL e Postgres, com a contagem de testes).
  - Merge, `git pull` na `master` e apagar a branch local e a remota.
  - Atualize a memória `boilerplate-update-roadmap` com o suporte a Postgres concluído.
