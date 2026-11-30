<?php

namespace App\Http\Requests;

use App\Helpers\Br\Cnpj;
use App\Helpers\Br\Date;
use App\Helpers\FileName;
use App\Helpers\Input;
use App\Http\FormRequest;
use App\Storage\MimeTypes;

/**
 * Formulario de exemplo do design system (/admin/design-system): todas as regras
 * brasileiras e a conversao para o formato do banco no transform(). Nada e gravado.
 */
class DesignSystemExampleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => 'required|email',
            'cpf' => 'nullable|cpf',
            'cnpj' => 'nullable|cnpj',
            'cep' => 'nullable|cep',
            'phone' => 'nullable|phone',
            'born_on' => 'required|date_br',
            'credit' => 'nullable|money',
            'weight' => 'nullable|weight',
            'quantity' => 'nullable|integer|between:1,100000',
            'code' => 'nullable|regex:/^[A-Z]{2}-\d{4}$/',
            'plan' => 'required|in:basic,pro,enterprise',
            'notes' => 'nullable|string|max:500',
            'accepted' => 'required',
            'attachment' => 'nullable|file|mimes:pdf,jpg,png|max_size:2048',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'email' => 'e-mail',
            'born_on' => 'data de nascimento',
            'credit' => 'crédito',
            'weight' => 'peso',
            'quantity' => 'quantidade',
            'code' => 'código',
            'plan' => 'plano',
            'notes' => 'observações',
            'accepted' => 'aceite dos termos',
            'attachment' => 'anexo',
        ];
    }

    public function messages(): array
    {
        return [
            'accepted.required' => 'Aceite os termos para continuar.',
            'code.regex' => 'Use o formato AA-0000 (ex.: AB-1234).',
        ];
    }

    public function redirectTo(): string
    {
        return '/admin/design-system#form-example';
    }

    /** Apara os textos e tira o separador de milhar da quantidade ("1.234" -> "1234", "1.5" nao). */
    protected function prepare(array $input): array
    {
        foreach ($input as $field => $value) {
            if (is_string($value)) {
                $input[$field] = trim($value);
            }
        }

        // So o milhar ("1.234", "12.345.678"): "1.5" segue como veio e a regra integer recusa.
        if (is_string($input['quantity'] ?? null) && preg_match('/^\d{1,3}(\.\d{3})+$/', $input['quantity']) === 1) {
            $input['quantity'] = str_replace('.', '', $input['quantity']);
        }

        return $input;
    }

    /** Formato do banco: data ISO, dinheiro em centavos, peso como decimal, CNPJ formatado. */
    protected function transform(array $data): array
    {
        $credit = $data['credit'] ?? '';
        unset($data['credit']);

        return array_merge($data, [
            'born_on' => Date::parse($data['born_on']),
            'credit_cents' => $credit === '' ? null : Input::money($credit),
            'weight' => ($data['weight'] ?? '') === '' ? null : Input::decimal($data['weight'], 3),
            'quantity' => ($data['quantity'] ?? '') === '' ? null : (int) $data['quantity'],
            'cnpj' => ($data['cnpj'] ?? '') === '' ? null : Cnpj::format($data['cnpj']),
            'accepted' => true,
            'attachment' => is_array($data['attachment'] ?? null) && static::isUpload($data['attachment']) ? static::fileSummary($data['attachment']) : null,
        ]);
    }

    /** So arquivo que veio de upload HTTP desta requisicao (a regra file ja exigiu isso). */
    protected static function isUpload(array $file): bool
    {
        return ($file['error'] ?? null) === UPLOAD_ERR_OK && is_string($file['tmp_name'] ?? null) && is_uploaded_file($file['tmp_name']);
    }

    /** O que o exemplo mostra do arquivo (nunca o caminho temporario). */
    protected static function fileSummary(array $file): array
    {
        return [
            'name' => FileName::clean((string) ($file['name'] ?? '')),
            'type' => MimeTypes::detect((string) $file['tmp_name']),
            'size' => (int) filesize((string) $file['tmp_name']),
        ];
    }
}
