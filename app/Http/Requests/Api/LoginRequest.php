<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\FormRequest;

/**
 * POST /api/v1/auth/login. "client" decide onde vai o refresh token:
 * native (padrao) no corpo; web em cookie HttpOnly (ADR 0001).
 */
final class LoginRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'email' => 'required|string|email|max:180',
            'password' => 'required|string|max:255',
            'client' => 'nullable|in:web,native',
        ];
    }

    public function attributes(): array
    {
        return ['email' => 'e-mail', 'password' => 'senha', 'client' => 'cliente'];
    }

    protected function prepare(array $input): array
    {
        if (is_string($input['email'] ?? null)) {
            $input['email'] = trim($input['email']);
        }

        return $input;
    }

    protected function transform(array $validated): array
    {
        $validated['client'] = ($validated['client'] ?? null) === 'web' ? 'web' : 'native';

        return $validated;
    }
}
