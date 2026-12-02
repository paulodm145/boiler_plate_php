<?php

use App\Core\Container;

/*
 * Registros do container de injecao de dependencia, carregados uma vez por
 * requisicao em public/index.php (e no bootstrap dos scripts CLI, quando existir).
 *
 * Classe concreta nao precisa de registro: o container cria sozinho e resolve o
 * construtor. Registre aqui so o que ele nao tem como adivinhar:
 *
 * - interface -> implementacao:
 *       $container->bind(PaymentGateway::class, fn () => new PagarmeGateway());
 * - uma instancia por processo (conexao, cliente HTTP, manager de driver):
 *       $container->singleton(CacheManager::class);
 * - construtor com valor de configuracao:
 *       $container->singleton(SmsClient::class, fn () => new SmsClient((string) config('services.sms.token')));
 *
 * Dependencia opcional com padrao (`?UserRepository $users = null`) so e
 * injetada se o tipo estiver registrado aqui; sem registro, vale o padrao.
 */
return function (Container $container): void {
};
