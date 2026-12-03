<?php

namespace App\Mail;

/** Boas-vindas ao cliente recem-cadastrado. Enviado pela fila (Mailer::queue). */
final class ClientWelcomeMail extends Mailable
{
    public function __construct(private readonly string $name)
    {
    }

    public function subject(): string
    {
        return 'Bem-vindo(a), ' . $this->name;
    }

    protected function view(): string
    {
        return 'client-welcome';
    }

    protected function data(): array
    {
        return ['name' => $this->name, 'appName' => (string) config('app.name', 'Admin')];
    }
}
