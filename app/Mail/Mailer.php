<?php

namespace App\Mail;

use App\Core\Config;
use App\Core\Logger;
use App\Queue\Queue;

/**
 * Envia Mailables pelo transporte da aplicacao:
 *
 *     Mailer::send((new PasswordResetMail($link))->to($email));
 *
 * MAIL_TRANSPORT=smtp|log no .env; vazio = smtp se houver servidor configurado,
 * senao log (o e-mail vai para storage/logs em vez de sumir). Nunca lanca:
 * falha vira false + warning no log. Nos testes, Mailer::fake().
 */
final class Mailer
{
    private static ?Transport $transport = null;

    private function __construct()
    {
    }

    public static function send(Mailable $mail): bool
    {
        try {
            $message = $mail->build();
        } catch (\Throwable $exception) {
            Logger::warning('E-mail nao montado', ['mail' => $mail::class, 'error' => $exception->getMessage()]);

            return false;
        }

        return self::sendMessage($message);
    }

    /** Envia uma mensagem ja montada (usado pelo SendMailJob). Nunca lanca. */
    public static function sendMessage(Message $message): bool
    {
        try {
            $sent = self::transport()->send($message);
        } catch (\Throwable $exception) {
            $sent = false;
        }

        if (!$sent) {
            Logger::warning('E-mail nao enviado', ['to' => array_column($message->to, 'address'), 'subject' => $message->subject]);
        }

        return $sent;
    }

    /**
     * Monta o e-mail agora (template, enderecos, anexos) e deixa o envio para o
     * worker, na fila $queue. false + warning no log se nao montar ou nao
     * enfileirar. Dentro de uma transacao, o job so e gravado no commit.
     */
    public static function queue(Mailable $mail, string $queue = 'emails'): bool
    {
        try {
            $data = $mail->build()->toArray();
        } catch (\Throwable $exception) {
            Logger::warning('E-mail nao montado', ['mail' => $mail::class, 'error' => $exception->getMessage()]);

            return false;
        }

        try {
            Queue::push(new SendMailJob(['message' => $data]), $queue);
        } catch (\Throwable $exception) {
            Logger::warning('E-mail nao enfileirado', ['mail' => $mail::class, 'error' => $exception->getMessage()]);

            return false;
        }

        return true;
    }

    public static function useTransport(Transport $transport): void
    {
        self::$transport = $transport;
    }

    /** Troca o transporte por um em memoria e o devolve (testes). */
    public static function fake(): ArrayTransport
    {
        $fake = new ArrayTransport();
        self::$transport = $fake;

        return $fake;
    }

    public static function reset(): void
    {
        self::$transport = null;
    }

    public static function defaultTransport(): Transport
    {
        $choice = (string) Config::get('mail.transport', '');

        if ($choice === 'log') {
            return new LogTransport();
        }

        if ($choice === 'smtp') {
            return new SmtpTransport();
        }

        try {
            $config = SmtpConfig::current();
        } catch (\Throwable $ignored) {
            return new LogTransport();
        }

        return trim((string) ($config['smtp_host'] ?? '')) !== '' ? new SmtpTransport($config) : new LogTransport();
    }

    private static function transport(): Transport
    {
        return self::$transport ??= self::defaultTransport();
    }
}
