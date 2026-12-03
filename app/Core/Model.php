<?php

namespace App\Core;

use App\Database\Database;
use App\Helpers\Uuid;
use DateTime;
use DateTimeZone;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

abstract class Model
{
    protected $table;
    // Por padrao uma coluna inteira auto-increment — save() casta o valor lido
    // de lastInsertId() pra (int). Um identificador publico nao-inteiro
    // (uuid) fica em $uuidColumn, coexistindo com esta PK, nunca a
    // substituindo. Tabela cuja PK vem do codigo (ex.: jti) declara
    // $incrementing = false.
    protected $primaryKey = 'id';
    protected bool $incrementing = true;
    protected $fillable = [];
    protected $guarded = ['*'];
    protected $casts = [];
    protected $timestamps = true;
    protected $uuidColumn;

    private $attributes = [];
    private $relations = [];
    private $exists = false;

    // Conexao explicita desta instancia (a do repositorio que a buscou ou criou).
    private ?Database $database = null;

    // Veio de uma lista com mais de um model: carregar relacao sob demanda aqui e N+1.
    private bool $inCollection = false;

    private static bool $preventLazyLoading = false;

    // Nome da conexao em config/database.php; null = a conexao padrao.
    protected ?string $connection = null;

    private static ?Database $forcedConnection = null;

    public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    public static function setConnection(Database $database): void
    {
        self::$forcedConnection = $database;
    }

    public static function forgetConnection(): void
    {
        self::$forcedConnection = null;
    }

    public static function connection(): Database
    {
        if (self::$forcedConnection !== null) {
            return self::$forcedConnection;
        }

        // getDefaultProperties() funciona mesmo em Model abstrato.
        $name = (new ReflectionClass(static::class))->getDefaultProperties()['connection'] ?? null;

        return Database::connection($name);
    }

    public static function hydrate(array $row, ?Database $database = null): self
    {
        $instance = new static();
        $instance->attributes = $row;
        $instance->exists = true;
        $instance->database = $database;

        return $instance;
    }

    public static function create(array $attributes): self
    {
        $model = new static($attributes);
        $model->save();

        return $model;
    }

    /** Consulta na conexao do model ($connection; null = a default). */
    public static function query(): QueryBuilder
    {
        return new QueryBuilder(static::class);
    }

    /**
     * Consulta numa conexao escolhida na hora, como o on() do Laravel: uma
     * Database (testes, duas sessoes), o nome de uma conexao de
     * config/database.php, ou null para a do proprio model.
     */
    public static function on(Database|string|null $connection): QueryBuilder
    {
        return new QueryBuilder(
            static::class,
            is_string($connection) ? Database::connection($connection) : $connection
        );
    }

    /** @internal usado pelo QueryBuilder::create() */
    public function useDatabase(?Database $database): void
    {
        $this->database = $database;
    }

    /** Conexao escolhida na hora para esta instancia (Model::on), ou null = a do model. */
    public function getDatabase(): ?Database
    {
        return $this->database;
    }

    /**
     * Fora de producao, acessar uma relacao nao carregada num model que veio
     * de uma lista lanca LazyLoadingException (N+1). Ligado em public/index.php
     * e no runner de testes; em producao a relacao carrega sob demanda.
     */
    public static function preventLazyLoading(bool $prevent = true): void
    {
        self::$preventLazyLoading = $prevent;
    }

    public function setRelation(string $name, $value): void
    {
        $this->relations[$name] = $value;
    }

    public function relationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relations);
    }

    /** @internal usado pelo QueryBuilder::get() quando a lista tem mais de um model */
    public function markInCollection(): void
    {
        $this->inCollection = true;
    }

    public static function find(int $id): ?self
    {
        $instance = new static();

        return static::query()->where($instance->getKeyName(), $id)->first();
    }

    public static function all(): array
    {
        return static::query()->get();
    }

    public static function findByUuid(string $uuid): ?self
    {
        $instance = new static();

        if ($instance->uuidColumn === null) {
            throw new RuntimeException(static::class . ' nao declarou $uuidColumn.');
        }

        return static::query()->where($instance->uuidColumn, $uuid)->first();
    }

    public function getTable(): string
    {
        if ($this->table === null) {
            throw new RuntimeException(static::class . ' precisa declarar $table.');
        }

        return $this->table;
    }

    public function getKeyName(): string
    {
        return $this->primaryKey;
    }

    public function fill(array $attributes): self
    {
        foreach ($attributes as $key => $value) {
            if ($this->isFillable($key)) {
                $this->setAttribute($key, $value);
            }
        }

        return $this;
    }

    public function getAttribute(string $name)
    {
        if (!array_key_exists($name, $this->attributes)) {
            return null;
        }

        $value = $this->attributes[$name];

        if ($value === null || !array_key_exists($name, $this->casts)) {
            return $value;
        }

        switch ($this->casts[$name]) {
            case 'int':
                return (int) $value;
            case 'float':
                return (float) $value;
            case 'bool':
                return (bool) $value;
            case 'array':
                $decoded = json_decode((string) $value, true);
                return $decoded === null ? [] : $decoded;
            case 'datetime':
                return $value === '' ? null : new DateTime($value, new DateTimeZone('UTC'));
            default:
                return $value;
        }
    }

    public function setAttribute(string $name, $value): void
    {
        if (array_key_exists($name, $this->casts)) {
            switch ($this->casts[$name]) {
                case 'int':
                    $value = (int) $value;
                    break;
                case 'float':
                    $value = (float) $value;
                    break;
                case 'bool':
                    $value = $value ? 1 : 0;
                    break;
                case 'array':
                    $value = json_encode($value);
                    break;
                case 'datetime':
                    if ($value instanceof DateTime) {
                        $value = $value->format('Y-m-d H:i:s');
                    }
                    break;
            }
        }

        $this->attributes[$name] = $value;
    }

    public function toArray(): array
    {
        $result = [];

        foreach (array_keys($this->attributes) as $key) {
            $value = $this->getAttribute($key);
            $result[$key] = $value instanceof DateTime ? $value->format('Y-m-d H:i:s') : $value;
        }

        return $result;
    }

    public function save(): self
    {
        if ($this->timestamps) {
            $now = gmdate('Y-m-d H:i:s');

            if (!$this->exists) {
                $this->attributes['created_at'] = $now;
            }

            $this->attributes['updated_at'] = $now;
        }

        if ($this->uuidColumn !== null && empty($this->attributes[$this->uuidColumn])) {
            $this->attributes[$this->uuidColumn] = Uuid::v4();
        }

        if ($this->exists) {
            $this->performUpdate();
        } else {
            $this->performInsert();
        }

        return $this;
    }

    public function delete(): void
    {
        if (!$this->exists || !array_key_exists($this->primaryKey, $this->attributes)) {
            throw new RuntimeException('Nao e possivel deletar um model que nao existe no banco.');
        }

        $this->db()->execute(
            'DELETE FROM ' . $this->getTable() . ' WHERE ' . $this->primaryKey . ' = :' . $this->primaryKey,
            [$this->primaryKey => $this->attributes[$this->primaryKey]]
        );

        $this->exists = false;
    }

    protected function hasMany(string $related, string $foreignKey, ?string $localKey = null): Relations\HasMany
    {
        $localKey = $localKey ?: $this->getKeyName();

        return new Relations\HasMany($related, $this, $foreignKey, $localKey);
    }

    protected function belongsTo(string $related, string $foreignKey, ?string $ownerKey = null): Relations\BelongsTo
    {
        $ownerKey = $ownerKey ?: (new $related())->getKeyName();

        return new Relations\BelongsTo($related, $this, $foreignKey, $ownerKey);
    }

    protected function hasOne(string $related, string $foreignKey, ?string $localKey = null): Relations\HasOne
    {
        $localKey = $localKey ?: $this->getKeyName();

        return new Relations\HasOne($related, $this, $foreignKey, $localKey);
    }

    protected function belongsToMany(string $related, string $pivotTable, string $foreignPivotKey, string $relatedPivotKey): Relations\BelongsToMany
    {
        return new Relations\BelongsToMany($related, $this, $pivotTable, $foreignPivotKey, $relatedPivotKey);
    }

    private function isFillable(string $key): bool
    {
        if (!empty($this->fillable)) {
            return in_array($key, $this->fillable, true);
        }

        return !in_array('*', $this->guarded, true) && !in_array($key, $this->guarded, true);
    }

    private function performInsert(): void
    {
        $columns = array_keys($this->attributes);
        $placeholders = array_map(function (string $column): string {
            return ':' . $column;
        }, $columns);

        $sql = 'INSERT INTO ' . $this->getTable()
            . ' (' . implode(', ', $columns) . ')'
            . ' VALUES (' . implode(', ', $placeholders) . ')';

        $this->db()->execute($sql, $this->attributes);

        if ($this->incrementing) {
            $this->attributes[$this->primaryKey] = (int) $this->db()->lastInsertId();
        }

        $this->exists = true;
    }

    private function performUpdate(): void
    {
        $assignments = [];
        $params = [];

        foreach ($this->attributes as $column => $value) {
            if ($column === $this->primaryKey) {
                continue;
            }

            $assignments[] = $column . ' = :' . $column;
            $params[$column] = $value;
        }

        $params[$this->primaryKey] = $this->attributes[$this->primaryKey];

        $sql = 'UPDATE ' . $this->getTable() . ' SET ' . implode(', ', $assignments)
            . ' WHERE ' . $this->primaryKey . ' = :' . $this->primaryKey;

        $this->db()->execute($sql, $params);
    }

    private function db(): Database
    {
        return $this->database ?? static::connection();
    }

    private function isRelationMethod(string $name): bool
    {
        if (!method_exists($this, $name)) {
            return false;
        }

        $reflection = new ReflectionMethod($this, $name);

        return $reflection->getDeclaringClass()->getName() !== self::class
            && $reflection->getNumberOfParameters() === 0;
    }

    public function __get($name)
    {
        if (array_key_exists($name, $this->attributes)) {
            return $this->getAttribute($name);
        }

        if (array_key_exists($name, $this->relations)) {
            return $this->relations[$name];
        }

        if ($this->isRelationMethod($name)) {
            $result = $this->$name();

            if ($result instanceof Relations\Relation) {
                if (self::$preventLazyLoading && $this->inCollection) {
                    throw LazyLoadingException::for($this, $name);
                }

                $this->relations[$name] = $result->getResults();

                return $this->relations[$name];
            }
        }

        return null;
    }

    public function __set($name, $value): void
    {
        $this->setAttribute($name, $value);
    }

    public function __isset($name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    public static function __callStatic($method, $args)
    {
        return call_user_func_array([static::query(), $method], $args);
    }
}
