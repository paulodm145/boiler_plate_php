<?php

namespace App\Mail;

use App\Queue\Job;
use RuntimeException;

/** Envia pela fila uma mensagem ja montada no request (Mailer::queue). */
final class SendMailJob extends Job
{
    public int $tries = 3;
    public array $backoff = [30, 120, 600];
    public int $timeout = 60;

    public function handle(): void
    {
        $message = Message::fromArray((array) ($this->data()['message'] ?? []));

        if (!Mailer::sendMessage($message)) {
            // Lancar faz a fila tentar de novo com o backoff (servidor SMTP fora do ar, por exemplo).
            throw new RuntimeException('Transporte nao enviou o e-mail "' . $message->subject . '".');
        }
    }
}
