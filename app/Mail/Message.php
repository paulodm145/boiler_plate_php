<?php

namespace App\Mail;

use InvalidArgumentException;

/**
 * Um e-mail pronto para o transporte. Imutavel e ja limpo: enderecos conferidos
 * e assunto/nomes sem quebra de linha (injecao de cabecalho).
 *
 * Endereco: 'ana@x.com' ou ['address' => 'ana@x.com', 'name' => 'Ana'].
 * Anexo: ['path' => '/caminho', 'name' => 'a.pdf'] ou ['content' => '...', 'name' => 'a.csv', 'mime' => 'text/csv'].
 */
final class Message
{
    /** @var array<int, array{address: string, name: string}> */
    public readonly array $to;
    public readonly array $cc;
    public readonly array $bcc;
    public readonly ?array $replyTo;
    public readonly string $subject;

    public function __construct(
        array $to,
        string $subject,
        public readonly string $html,
        public readonly string $text,
        array $cc = [],
        array $bcc = [],
        string|array|null $replyTo = null,
        public readonly array $attachments = []
    ) {
        if ($to === []) {
            throw new InvalidArgumentException('E-mail sem destinatario.');
        }

        $this->to = self::addresses($to);
        $this->cc = self::addresses($cc);
        $this->bcc = self::addresses($bcc);
        $this->replyTo = $replyTo === null ? null : self::address($replyTo);
        $this->subject = self::oneLine($subject);
    }

    /**
     * Forma serializavel (JSON) para a fila: anexos viram conteudo em base64,
     * inclusive os por caminho, lidos agora (o arquivo pode sumir antes do worker).
     */
    public function toArray(): array
    {
        $attachments = [];

        foreach ($this->attachments as $attachment) {
            if (isset($attachment['path'])) {
                $content = @file_get_contents((string) $attachment['path']);

                if ($content === false) {
                    throw new InvalidArgumentException('Anexo nao encontrado: ' . basename((string) $attachment['path']));
                }

                $name = (string) ($attachment['name'] ?? basename((string) $attachment['path']));
            } else {
                $content = (string) ($attachment['content'] ?? '');
                $name = (string) ($attachment['name'] ?? 'anexo');
            }

            $attachments[] = ['name' => $name, 'mime' => (string) ($attachment['mime'] ?? ''), 'content_base64' => base64_encode($content)];
        }

        return [
            'to' => $this->to,
            'cc' => $this->cc,
            'bcc' => $this->bcc,
            'reply_to' => $this->replyTo,
            'subject' => $this->subject,
            'html' => $this->html,
            'text' => $this->text,
            'attachments' => $attachments,
        ];
    }

    /** Inverso de toArray(); os enderecos passam pela mesma validacao do construtor. */
    public static function fromArray(array $data): self
    {
        $attachments = [];

        foreach ((array) ($data['attachments'] ?? []) as $attachment) {
            $content = base64_decode((string) ($attachment['content_base64'] ?? ''), true);

            if ($content === false) {
                throw new InvalidArgumentException('Anexo com base64 invalido.');
            }

            $attachments[] = ['content' => $content, 'name' => (string) ($attachment['name'] ?? 'anexo'), 'mime' => (string) ($attachment['mime'] ?? '')];
        }

        return new self(
            (array) ($data['to'] ?? []),
            (string) ($data['subject'] ?? ''),
            (string) ($data['html'] ?? ''),
            (string) ($data['text'] ?? ''),
            (array) ($data['cc'] ?? []),
            (array) ($data['bcc'] ?? []),
            $data['reply_to'] ?? null,
            $attachments
        );
    }

    /** Texto de cabecalho em uma linha so: \r e \n viram espaco. */
    public static function oneLine(string $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $value));
    }

    private static function addresses(array $list): array
    {
        return array_map([self::class, 'address'], array_values($list));
    }

    /** @return array{address: string, name: string} */
    private static function address(string|array $entry): array
    {
        $address = trim(is_array($entry) ? (string) ($entry['address'] ?? '') : $entry);
        $name = is_array($entry) ? self::oneLine((string) ($entry['name'] ?? '')) : '';

        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Endereco de e-mail invalido: ' . $address);
        }

        return ['address' => $address, 'name' => $name];
    }
}
