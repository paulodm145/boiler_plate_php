<?php

namespace App\Database;

use App\Core\Config;
use App\Database\Dialect\Dialect;
use App\Database\Dialect\MySqlDialect;
use App\Database\Dialect\PostgresDialect;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;

class Database
{
    private PDO $pdo;

    private ?string $driver;

    private ?Dialect $dialect = null;

    /** @var array<string, Database> Conexoes ja abertas nesta requisicao, por nome. */
    private static array $connections = [];

    /** Configuracao lida de config/database.php (ou injetada por useConfig()). */
    private static ?array $config = null;

    /** Configuracao injetada pelos testes; null = ler config/database.php. */
    private static ?array $configOverride = null;

    /** Estado de transacao por conexao PDO (profundidade e se uma interna falhou). */
    private static ?\WeakMap $transactions = null;

    /**
     * Sem PDO, abre a conexao default de config/database.php. Os testes
     * passam seu proprio PDO (e, se quiserem, o driver).
     */
    public function __construct(?PDO $pdo = null, ?string $driver = null)
    {
        if ($pdo === null) {
            $config = self::connectionConfig(self::defaultName());
            $pdo = Connector::connect($config);
            $driver ??= (string) $config['driver'];
        }

        $this->pdo = $pdo;
        $this->driver = $driver;
    }

    /**
     * Conexao compartilhada por nome dentro da requisicao/processo. Sem nome,
     * devolve a `default` de config/database.php; se a default estiver vazia
     * ou nao existir no array, a primeira conexao do array. Evita abrir um
     * handshake por `new Database()` (Repositories/Migrator sem Database
     * injetado). Nunca use isto em teste sem setConnection(): testes sempre
     * injetam sua propria Database isolada, ligada ao banco de teste.
     */
    public static function connection(?string $name = null): self
    {
        $name ??= self::defaultName();

        if (!isset(self::$connections[$name])) {
            $config = self::connectionConfig($name);
            self::$connections[$name] = new self(Connector::connect($config), (string) $config['driver']);
        }

        return self::$connections[$name];
    }

    /** O mesmo que connection() sem nome: a conexao principal. */
    public static function shared(): self
    {
        return self::connection();
    }

    /** Registra uma conexao pronta com o nome dado (para os testes). */
    public static function setConnection(string $name, Database $database): void
    {
        self::$connections[$name] = $database;
    }

    /** Esquece as conexoes abertas e a configuracao lida. */
    public static function reset(): void
    {
        self::$connections = [];
        self::$config = null;
        Config::reset('database');
    }

    /** Usa esta configuracao no lugar de config/database.php (para os testes); null volta ao arquivo. */
    public static function useConfig(?array $config): void
    {
        self::$configOverride = $config;
        self::$config = null;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** `mysql` ou `pgsql`. Sem driver informado no construtor, vem do PDO. */
    public function driver(): string
    {
        return $this->driver ??= (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** Diferencas de SQL do driver desta conexao. */
    public function dialect(): Dialect
    {
        return $this->dialect ??= match ($this->driver()) {
            'mysql' => new MySqlDialect(),
            'pgsql' => new PostgresDialect(),
            default => throw new InvalidArgumentException('Driver sem dialeto: ' . $this->driver()),
        };
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $result = $this->query($sql, $params)->fetch();

        return $result === false ? null : $result;
    }

    public function execute(string $sql, array $params = []): bool
    {
        return $this->query($sql, $params)->rowCount() >= 0;
    }

    public function lastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }

    /**
     * Roda $fn numa transacao e devolve o retorno dele. Reentrante: so o nivel
     * mais externo faz commit/rollback. Se um nivel interno falhar, tudo e
     * desfeito ao sair do externo, mesmo que alguem tenha capturado a excecao.
     */
    public function transaction(callable $fn): mixed
    {
        $state = $this->transactionState();

        if ($state->depth === 0) {
            $this->pdo->beginTransaction();
        }

        $state->depth++;

        try {
            $result = $fn();
        } catch (\Throwable $exception) {
            $state->depth--;

            if ($state->depth > 0) {
                $state->rollbackOnly = true;

                throw $exception;
            }

            $state->rollbackOnly = false;
            $state->afterCommit = [];

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }

        $state->depth--;

        if ($state->depth > 0) {
            return $result;
        }

        if ($state->rollbackOnly) {
            $state->rollbackOnly = false;
            $state->afterCommit = [];

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw new \RuntimeException('Transacao interna falhou; tudo foi desfeito.');
        }

        $this->pdo->commit();

        $callbacks = $state->afterCommit;
        $state->afterCommit = [];

        foreach ($callbacks as $callback) {
            $callback();
        }

        return $result;
    }

    /**
     * Roda $fn depois do commit da transacao mais externa desta conexao (ou na
     * hora, se nao houver transacao). No rollback, $fn e descartado. Usado para
     * efeitos que nao podem acontecer antes dos dados existirem, como enfileirar
     * um job que vai ler a linha recem-gravada.
     */
    public function afterCommit(callable $fn): void
    {
        $state = $this->transactionState();

        if ($state->depth === 0) {
            $fn();

            return;
        }

        $state->afterCommit[] = $fn;
    }

    private function transactionState(): \stdClass
    {
        self::$transactions ??= new \WeakMap();

        return self::$transactions[$this->pdo] ??= (object) ['depth' => 0, 'rollbackOnly' => false, 'afterCommit' => []];
    }

    private static function config(): array
    {
        if (self::$config === null) {
            $config = self::$configOverride ?? Config::get('database', []);
            self::$config = is_array($config) ? $config : [];
        }

        return self::$config;
    }

    private static function defaultName(): string
    {
        $config = self::config();
        $connections = $config['connections'] ?? [];
        $default = (string) ($config['default'] ?? '');

        if ($default !== '' && isset($connections[$default])) {
            return $default;
        }

        $first = array_key_first($connections);

        if ($first === null) {
            throw new RuntimeException('Nenhuma conexao de banco configurada em config/database.php.');
        }

        return (string) $first;
    }

    private static function connectionConfig(string $name): array
    {
        $connections = self::config()['connections'] ?? [];

        if (!isset($connections[$name]) || !is_array($connections[$name])) {
            throw new RuntimeException(
                'Conexao de banco "' . $name . '" nao existe em config/database.php.'
            );
        }

        return $connections[$name];
    }
}
