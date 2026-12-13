<?php

namespace App\Crud\Grid;

use InvalidArgumentException;
use LogicException;

/**
 * Acao de uma linha da Grid. A URL leva placeholders com o identificador
 * publico da linha ({uuid}, {slug}); {id} e recusado, porque o id interno
 * nunca vai para a URL (ADR 0004).
 *
 *     Action::edit('/admin/clients/{uuid}/edit');
 *     Action::delete('/admin/clients/{uuid}/delete');   // form POST com CSRF e data-confirm-danger
 *     Action::link('/admin/clients/{uuid}', 'Ver');
 */
final class Action
{
    private const PLACEHOLDER = '/\{([a-z_][a-z0-9_]*)\}/';

    private function __construct(
        private readonly string $kind,
        private readonly string $urlPattern,
        private readonly string $label,
        private readonly ?string $confirm
    ) {
        preg_match_all(self::PLACEHOLDER, $urlPattern, $matches);

        if (in_array('id', $matches[1], true)) {
            throw new InvalidArgumentException("Action: '{$urlPattern}' usa {id}; use o identificador publico ({uuid}, {slug})");
        }
    }

    public static function edit(string $url, string $label = 'Editar'): self
    {
        return new self('link', $url, $label, null);
    }

    public static function delete(
        string $url,
        string $label = 'Excluir',
        string $confirm = 'Excluir este registro? Esta ação não pode ser desfeita.'
    ): self {
        return new self('delete', $url, $label, $confirm);
    }

    public static function link(string $url, string $label): self
    {
        return new self('link', $url, $label, null);
    }

    /** 'link' (um <a>) ou 'delete' (form POST com CSRF). */
    public function kind(): string
    {
        return $this->kind;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function confirm(): ?string
    {
        return $this->confirm;
    }

    /** URL da linha, com cada placeholder trocado pelo valor (rawurlencode). */
    public function url(array $row): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, function (array $match) use ($row): string {
            $value = $row[$match[1]] ?? null;

            if ($value === null || $value === '') {
                throw new LogicException("Action '{$this->urlPattern}': a linha nao tem '{$match[1]}'; inclua a coluna no select");
            }

            return rawurlencode((string) $value);
        }, $this->urlPattern);
    }
}
