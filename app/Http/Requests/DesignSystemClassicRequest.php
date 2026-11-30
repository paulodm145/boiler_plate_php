<?php

namespace App\Http\Requests;

use App\Http\FormRequest;

/** Formulario classico (sem AJAX) do design system: volta com erros e old() pelo 303. */
final class DesignSystemClassicRequest extends FormRequest
{
    public function rules(): array
    {
        return ['classic_name' => 'required|string|max:60', 'classic_date' => 'required|date_br'];
    }

    public function attributes(): array
    {
        return ['classic_name' => 'nome', 'classic_date' => 'data'];
    }

    public function redirectTo(): string
    {
        return '/admin/design-system#form-classic';
    }
}
