<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\ContainerException;
use App\Core\Router;

echo "\nContainer\n";

interface ContainerTestClock
{
    public function now(): string;
}

final class ContainerTestFixedClock implements ContainerTestClock
{
    public function __construct(private string $time = '2026-12-02 10:00:00')
    {
    }

    public function now(): string
    {
        return $this->time;
    }
}

final class ContainerTestNoArgs
{
}

final class ContainerTestNeedsConcrete
{
    public function __construct(public ContainerTestNoArgs $dependency)
    {
    }
}

final class ContainerTestNeedsInterface
{
    public function __construct(public ContainerTestClock $clock)
    {
    }
}

final class ContainerTestOptional
{
    public function __construct(public ?ContainerTestNoArgs $dependency = null)
    {
    }
}

final class ContainerTestScalar
{
    public function __construct(public string $token, public int $retries = 3)
    {
    }
}

final class ContainerTestCycleA
{
    public function __construct(ContainerTestCycleB $b)
    {
    }
}

final class ContainerTestCycleB
{
    public function __construct(ContainerTestCycleA $a)
    {
    }
}

final class ContainerTestController
{
    public static ?ContainerTestClock $seen = null;

    public function __construct(private ContainerTestClock $clock)
    {
    }

    public function show(string $id): void
    {
        self::$seen = $this->clock;
    }
}

it('cria classe concreta sem registro e resolve o construtor recursivamente', function (): void {
    $object = (new Container())->make(ContainerTestNeedsConcrete::class);

    assertTrue($object->dependency instanceof ContainerTestNoArgs);
});

it('interface sem registro lanca erro dizendo onde registrar', function (): void {
    try {
        (new Container())->make(ContainerTestNeedsInterface::class);
        throw new RuntimeException('deveria ter lancado');
    } catch (ContainerException $exception) {
        assertContains('ContainerTestClock', $exception->getMessage());
        assertContains('app/bindings.php', $exception->getMessage());
    }
});

it('bind de interface para implementacao e injetado no construtor', function (): void {
    $container = new Container();
    $container->bind(ContainerTestClock::class, fn () => new ContainerTestFixedClock('12:00'));

    assertSame('12:00', $container->make(ContainerTestNeedsInterface::class)->clock->now());
});

it('bind cria uma instancia nova a cada make; singleton reaproveita', function (): void {
    $container = new Container();
    $container->bind(ContainerTestNoArgs::class);
    assertFalse($container->make(ContainerTestNoArgs::class) === $container->make(ContainerTestNoArgs::class));

    $container->singleton(ContainerTestNoArgs::class);
    assertTrue($container->make(ContainerTestNoArgs::class) === $container->make(ContainerTestNoArgs::class));
});

it('instance devolve sempre o objeto registrado (fakes nos testes)', function (): void {
    $container = new Container();
    $fake = new ContainerTestFixedClock('fake');
    $container->instance(ContainerTestClock::class, $fake);

    assertTrue($container->make(ContainerTestNeedsInterface::class)->clock === $fake);
});

it('parametro opcional sem registro fica com o padrao; com registro e injetado', function (): void {
    $container = new Container();
    assertSame(null, $container->make(ContainerTestOptional::class)->dependency);

    $container->singleton(ContainerTestNoArgs::class);
    assertTrue($container->make(ContainerTestOptional::class)->dependency instanceof ContainerTestNoArgs);
});

it('parametros por nome no make e padrao de escalar', function (): void {
    $object = (new Container())->make(ContainerTestScalar::class, ['token' => 'abc']);

    assertSame('abc', $object->token);
    assertSame(3, $object->retries);
});

it('escalar obrigatorio sem valor lanca erro com classe e parametro', function (): void {
    try {
        (new Container())->make(ContainerTestScalar::class);
        throw new RuntimeException('deveria ter lancado');
    } catch (ContainerException $exception) {
        assertContains('$token', $exception->getMessage());
        assertContains('ContainerTestScalar', $exception->getMessage());
    }
});

it('dependencia circular lanca erro com o caminho em vez de estourar a pilha', function (): void {
    try {
        (new Container())->make(ContainerTestCycleA::class);
        throw new RuntimeException('deveria ter lancado');
    } catch (ContainerException $exception) {
        assertContains('circular', $exception->getMessage());
        assertContains('ContainerTestCycleB', $exception->getMessage());
    }
});

it('factory recebe o container e pode pedir outras dependencias', function (): void {
    $container = new Container();
    $container->bind(ContainerTestClock::class, fn () => new ContainerTestFixedClock('via-factory'));
    $container->bind(ContainerTestNeedsInterface::class, fn (Container $c) => new ContainerTestNeedsInterface($c->make(ContainerTestClock::class)));

    assertSame('via-factory', $container->make(ContainerTestNeedsInterface::class)->clock->now());
});

it('classe inexistente lanca ContainerException', function (): void {
    assertThrows(fn () => (new Container())->make('App\\NaoExiste\\Classe'));
});

it('app() devolve o container global e resolve por ele', function (): void {
    $previous = Container::getInstance();
    $container = new Container();
    Container::setInstance($container);

    try {
        assertTrue(app() === $container);
        $container->instance(ContainerTestClock::class, new ContainerTestFixedClock('global'));
        assertSame('global', app(ContainerTestClock::class)->now());
    } finally {
        Container::setInstance($previous);
    }
});

it('Router cria o controller pelo container, com dependencia no construtor', function (): void {
    $container = new Container();
    $clock = new ContainerTestFixedClock('router');
    $container->instance(ContainerTestClock::class, $clock);

    $router = new Router($container);
    $router->get('/relogio/{id}', [ContainerTestController::class, 'show']);
    ContainerTestController::$seen = null;

    $router->dispatch('GET', '/relogio/1');

    assertTrue(ContainerTestController::$seen === $clock);
});
