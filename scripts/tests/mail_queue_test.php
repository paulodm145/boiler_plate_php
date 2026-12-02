<?php

declare(strict_types=1);

use App\Mail\Mailable;
use App\Mail\Mailer;
use App\Mail\Message;
use App\Mail\SendMailJob;
use App\Mail\Transport;
use App\Queue\Queue;

echo "\nMail pela fila\n";

final class MailQueueTestMail extends Mailable
{
    public function __construct(private readonly string $recipient, private readonly string $file = '')
    {
    }

    public function subject(): string
    {
        return 'Relatorio pronto';
    }

    protected function view(): string
    {
        return 'password-reset';
    }

    protected function data(): array
    {
        return ['link' => 'https://exemplo.com/x', 'minutes' => 30];
    }

    protected function attachments(): array
    {
        return $this->file === '' ? [] : [['path' => $this->file, 'name' => 'relatorio.bin']];
    }

    public function build(): Message
    {
        $this->to($this->recipient, 'Ana');

        return parent::build();
    }
}

final class MailQueueRefusingTransport implements Transport
{
    public function send(Message $message): bool
    {
        return false;
    }
}

it('Message::toArray e fromArray fazem ida e volta exata, com anexo binario', function (): void {
    $binary = random_bytes(64) . "\0\xff";
    $message = new Message(
        [['address' => 'ana@exemplo.com', 'name' => 'Ana']],
        'Assunto',
        '<p>Olá</p>',
        'Olá',
        ['cc@exemplo.com'],
        ['bcc@exemplo.com'],
        ['address' => 'resp@exemplo.com', 'name' => 'Resp'],
        [['content' => $binary, 'name' => 'dados.bin', 'mime' => 'application/octet-stream']]
    );

    $array = $message->toArray();
    assertSame($array, json_decode(json_encode($array), true), 'sobrevive a JSON');
    $copy = Message::fromArray($array);

    assertSame($message->to, $copy->to);
    assertSame($message->cc, $copy->cc);
    assertSame($message->bcc, $copy->bcc);
    assertSame($message->replyTo, $copy->replyTo);
    assertSame($message->subject, $copy->subject);
    assertSame($message->html, $copy->html);
    assertSame($message->text, $copy->text);
    assertSame($binary, $copy->attachments[0]['content']);
    assertSame('dados.bin', $copy->attachments[0]['name']);
});

it('anexo por caminho e lido na hora de enfileirar (o arquivo pode sumir antes do worker)', function (): void {
    $path = tempDir() . '/arquivo.bin';
    file_put_contents($path, 'conteudo');
    $array = (new Message(['ana@exemplo.com'], 'x', '<p>x</p>', 'x', [], [], null, [['path' => $path, 'name' => 'a.bin']]))->toArray();
    unlink($path);

    assertSame('conteudo', Message::fromArray($array)->attachments[0]['content']);
});

it('Mailer::queue grava o job e o worker entrega a mesma mensagem', function (): void {
    workerTestSetup();
    $fake = Mailer::fake();

    try {
        assertTrue(Mailer::queue(new MailQueueTestMail('ana@exemplo.com')));
        assertSame(null, $fake->last(), 'nada enviado no request');
        assertSame(1, Queue::size('emails'));

        assertSame('processed', workerFor(['--queue=emails'])->runNextJob());
        assertSame('Relatorio pronto', $fake->last()->subject);
        assertSame('ana@exemplo.com', $fake->last()->to[0]['address']);
        assertContains('https://exemplo.com/x', $fake->last()->html);
    } finally {
        Mailer::reset();
        workerTestTeardown();
    }
});

it('transporte que recusa faz o job voltar para a fila', function (): void {
    workerTestSetup();
    Mailer::useTransport(new MailQueueRefusingTransport());

    try {
        Mailer::queue(new MailQueueTestMail('ana@exemplo.com'));
        assertSame('released', workerFor(['--queue=emails'])->runNextJob());
        assertSame(1, Queue::size('emails'));
        assertSame(3, (new SendMailJob())->tries);
    } finally {
        Mailer::reset();
        workerTestTeardown();
    }
});

it('Mailer::queue com endereco invalido devolve false e nao enfileira', function (): void {
    workerTestSetup();

    try {
        assertFalse(Mailer::queue(new MailQueueTestMail('nao-e-email')));
        assertSame(0, Queue::size('emails'));
    } finally {
        workerTestTeardown();
    }
});
