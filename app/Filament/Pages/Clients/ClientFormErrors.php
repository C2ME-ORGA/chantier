<?php

namespace App\Filament\Pages\Clients;

use Illuminate\Validation\ValidationException;

final class ClientFormErrors
{
    /**
     * Re-map domain validation errors to a Filament form state path.
     *
     * @param  array<string, string>  $fieldMap
     *
     * @throws ValidationException
     */
    public static function rethrow(ValidationException $exception, string $statePath, array $fieldMap = []): never
    {
        $errors = [];

        foreach ($exception->errors() as $field => $messages) {
            $target = $fieldMap[$field] ?? $field;
            $errors[$statePath.'.'.$target] = $messages;
        }

        throw ValidationException::withMessages($errors);
    }
}
