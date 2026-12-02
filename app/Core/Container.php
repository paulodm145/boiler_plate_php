<?php

namespace App\Core;

use Closure;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Container de injecao de dependencia, pequeno e sem magia alem do autowiring
 * por construtor:
 *
 *     $container->bind(Clock::class, fn () => new SystemClock());            // nova instancia a cada make()
 *     $container->singleton(CacheManager::class);                           // uma por processo
 *     $container->instance(Mailer::class, $fake);                           // objeto pronto (testes)
 *     $service = $container->make(UserService::class);                     // resolve o construtor
 *
 * Os registros do projeto ficam em app/bindings.php. O Router cria controllers
 * e middlewares por aqui, entao um controller pode pedir dependencias no
 * construtor.
 *
 * Autowiring de um parametro do construtor, nesta ordem:
 * 1. valor passado em make($classe, ['nome' => valor]);
 * 2. tipo de classe/interface com registro no container;
 * 3. valor padrao do parametro (ex.: `?UserRepository $users = null` continua
 *    caindo no padrao, a classe decide o que fazer com o null);
 * 4. tipo de classe concreta sem registro: o container cria (recursivo);
 * 5. senao, ContainerException dizendo qual parametro de qual classe faltou.
 *
 * Interface ou classe abstrata sem registro nunca e adivinhada.
 */
final class Container
{
    private static ?self $instance = null;

    /** @var array<string, array{factory: Closure, shared: bool}> */
    private array $bindings = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, true> classes sendo construidas agora (deteccao de ciclo) */
    private array $building = [];

    /** O container da aplicacao; criado vazio na primeira chamada. */
    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** Troca o container global (bootstrap e testes); null descarta. */
    public static function setInstance(?self $container): void
    {
        self::$instance = $container;
    }

    /**
     * Registra como criar $abstract. Sem $factory, a propria classe e
     * construida com autowiring. A factory recebe o container.
     */
    public function bind(string $abstract, ?Closure $factory = null): void
    {
        $this->register($abstract, $factory, false);
    }

    /** Igual ao bind(), mas a mesma instancia e reaproveitada no processo. */
    public function singleton(string $abstract, ?Closure $factory = null): void
    {
        $this->register($abstract, $factory, true);
    }

    /** Registra um objeto ja criado (ex.: um fake nos testes). */
    public function instance(string $abstract, object $object): object
    {
        $this->instances[$abstract] = $object;

        return $object;
    }

    /** true se ha registro ou instancia para $abstract (autowiring nao conta). */
    public function has(string $abstract): bool
    {
        return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]);
    }

    /**
     * @template T of object
     * @param class-string<T>|string $abstract
     * @param array<string, mixed> $parameters valores por nome de parametro do construtor
     * @return T|object
     */
    public function make(string $abstract, array $parameters = []): object
    {
        if ($parameters === [] && isset($this->instances[$abstract])) {
            return $this->instances[$abstract];
        }

        $binding = $this->bindings[$abstract] ?? null;

        if (isset($this->building[$abstract])) {
            throw new ContainerException(
                'Dependencia circular ao resolver ' . $abstract . ': ' . implode(' -> ', array_keys($this->building)) . ' -> ' . $abstract . '.'
            );
        }

        $this->building[$abstract] = true;

        try {
            $object = $binding === null
                ? $this->build($abstract, $parameters)
                : ($binding['factory'])($this, $parameters);
        } finally {
            unset($this->building[$abstract]);
        }

        if (!is_object($object)) {
            throw new ContainerException('O registro de ' . $abstract . ' nao devolveu um objeto.');
        }

        if ($binding !== null && $binding['shared'] && $parameters === []) {
            $this->instances[$abstract] = $object;
        }

        return $object;
    }

    /** Esquece a instancia compartilhada de $abstract (o registro continua). */
    public function forgetInstance(string $abstract): void
    {
        unset($this->instances[$abstract]);
    }

    /** Esquece registros e instancias. */
    public function flush(): void
    {
        $this->bindings = [];
        $this->instances = [];
        $this->building = [];
    }

    private function register(string $abstract, ?Closure $factory, bool $shared): void
    {
        unset($this->instances[$abstract]);

        $this->bindings[$abstract] = [
            'factory' => $factory ?? fn (self $container, array $parameters): object => $container->build($abstract, $parameters),
            'shared' => $shared,
        ];
    }

    /** @param array<string, mixed> $parameters */
    private function build(string $class, array $parameters): object
    {
        try {
            $reflection = new ReflectionClass($class);
        } catch (ReflectionException $exception) {
            throw new ContainerException('Classe ' . $class . ' nao existe.', 0, $exception);
        }

        if (!$reflection->isInstantiable()) {
            throw new ContainerException(
                $class . ' nao pode ser instanciada (interface, classe abstrata ou construtor privado). '
                . 'Registre qual implementacao usar em app/bindings.php.'
            );
        }

        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $arguments[] = $this->resolveParameter($class, $parameter, $parameters);
        }

        return $reflection->newInstanceArgs($arguments);
    }

    /** @param array<string, mixed> $parameters */
    private function resolveParameter(string $class, ReflectionParameter $parameter, array $parameters): mixed
    {
        $name = $parameter->getName();

        if (array_key_exists($name, $parameters)) {
            return $parameters[$name];
        }

        $type = $parameter->getType();
        $typeName = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;

        if ($typeName !== null && $this->has($typeName)) {
            return $this->make($typeName);
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($typeName !== null) {
            return $this->make($typeName);
        }

        if ($parameter->allowsNull()) {
            return null;
        }

        throw new ContainerException(
            'Nao foi possivel resolver o parametro $' . $name . ' de ' . $class
            . ': sem tipo de classe e sem valor padrao. Passe em make(' . $class . '::class, [\'' . $name . '\' => ...]) '
            . 'ou registre uma factory em app/bindings.php.'
        );
    }
}
