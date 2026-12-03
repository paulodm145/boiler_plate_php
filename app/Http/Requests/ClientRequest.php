<?php

namespace App\Http\Requests;

use App\Helpers\Br\Cep;
use App\Helpers\Br\Cnpj;
use App\Helpers\Br\Cpf;
use App\Helpers\Br\Date;
use App\Helpers\Br\Phone;
use App\Helpers\Input;
use App\Http\FormRequest;
use App\Models\Client;

/**
 * Regras de formato do cadastro de cliente, comuns a criar e editar. O CPF ou
 * o CNPJ e obrigatorio conforme o tipo escolhido; o outro campo e ignorado.
 * CPF/CNPJ repetido e regra de negocio: quem confere e o ClientService.
 */
abstract class ClientRequest extends FormRequest
{
    private string $personType = '';

    public function rules(): array
    {
        $isCompany = $this->personType === Client::COMPANY;

        return [
            'person_type' => 'required|in:pf,pj',
            'name' => 'required|string|max:160',
            'cpf' => $isCompany ? 'nullable|string' : 'required|cpf',
            'cnpj' => $isCompany ? 'required|cnpj' : 'nullable|string',
            'email' => 'nullable|email|max:180',
            'phone' => 'nullable|phone',
            'cep' => 'nullable|cep',
            'birth_date' => 'nullable|date_br',
            'credit_limit' => 'nullable|money',
            'notes' => 'nullable|string|max:2000',
            'contract' => 'nullable|file|mimes:pdf,jpg,png|max_size:5120',
            'remove_contract' => 'nullable|in:1',
        ];
    }

    public function attributes(): array
    {
        return [
            'person_type' => 'tipo de pessoa',
            'name' => $this->personType === Client::COMPANY ? 'razão social' : 'nome',
            'cpf' => 'CPF',
            'cnpj' => 'CNPJ',
            'email' => 'e-mail',
            'phone' => 'telefone',
            'cep' => 'CEP',
            'birth_date' => $this->personType === Client::COMPANY ? 'data de fundação' : 'data de nascimento',
            'credit_limit' => 'limite de crédito',
            'notes' => 'observações',
            'contract' => 'contrato',
        ];
    }

    protected function prepare(array $input): array
    {
        foreach ($input as $field => $value) {
            if (is_string($value)) {
                $input[$field] = trim($value);
            }
        }

        $this->personType = is_string($input['person_type'] ?? null) ? $input['person_type'] : '';

        return $input;
    }

    /** Formato do banco: documento e contatos formatados, data ISO, dinheiro em centavos. */
    protected function transform(array $data): array
    {
        $isCompany = $data['person_type'] === Client::COMPANY;
        $blank = static fn (string $field): bool => ($data[$field] ?? '') === '' || $data[$field] === null;

        return [
            'person_type' => $data['person_type'],
            'name' => $data['name'],
            'document' => $isCompany ? Cnpj::format($data['cnpj']) : Cpf::format($data['cpf']),
            'email' => $blank('email') ? null : mb_strtolower($data['email']),
            'phone' => $blank('phone') ? null : Phone::format($data['phone']),
            'cep' => $blank('cep') ? null : Cep::format($data['cep']),
            'birth_date' => $blank('birth_date') ? null : Date::parse($data['birth_date']),
            'credit_limit_cents' => $blank('credit_limit') ? 0 : (int) Input::money($data['credit_limit']),
            'notes' => $blank('notes') ? null : $data['notes'],
            'remove_contract' => ($data['remove_contract'] ?? null) === '1',
        ];
    }

    /** O campo do documento conforme o tipo (para mostrar o erro de CPF/CNPJ repetido). */
    public static function documentField(string $personType): string
    {
        return $personType === Client::COMPANY ? 'cnpj' : 'cpf';
    }
}
