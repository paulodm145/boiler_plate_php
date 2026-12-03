<?php

use App\Cache\CacheManager;
use App\Core\Container;
use App\Lock\LockManager;
use App\Queue\QueueManager;
use App\Storage\StorageManager;

/*
 * Registros do container de injecao de dependencia, carregados uma vez por
 * requisicao em public/index.php e em scripts/bootstrap.php (CLI).
 *
 * Classe concreta nao precisa de registro: o container cria sozinho e resolve o
 * construtor. Registre aqui so o que ele nao tem como adivinhar:
 *
 * - interface -> implementacao:
 *       $container->bind(PaymentGateway::class, fn () => new PagarmeGateway());
 * - uma instancia por processo (conexao, cliente HTTP, manager de driver):
 *       $container->singleton(CacheManager::class);
    $container->singleton(QueueManager::class);
 * - construtor com valor de configuracao:
 *       $container->singleton(SmsClient::class, fn () => new SmsClient((string) config('services.sms.token')));
 *
 * Dependencia opcional com padrao (`?UserRepository $users = null`) so e
 * injetada se o tipo estiver registrado aqui; sem registro, vale o padrao.
 */
return function (Container $container): void {
    // Uma instancia por processo: o provider guarda os locks segurados por esta conexao.
    $container->singleton(LockManager::class);
    $container->singleton(CacheManager::class);
    $container->singleton(QueueManager::class);
    // Um Disk por nome: clientes HTTP e tokens de acesso reaproveitados no processo.
    $container->singleton(StorageManager::class);
};
