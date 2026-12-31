<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class TriggerAutomationRequest extends FormRequest
{
    /**
     * The payload is copied into every run's context, so it stays small.
     */
    public const int MAX_DATA_KEYS = 50;

    public const int MAX_DATA_VALUE_LENGTH = 1000;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'audience' => ['nullable', 'uuid'],
            'data' => ['nullable', 'array', 'max:'.self::MAX_DATA_KEYS],
            'data.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value)) {
                    $fail(__('Trigger data values must be text, numbers or booleans.'));
                } elseif (is_string($value) && mb_strlen($value) > self::MAX_DATA_VALUE_LENGTH) {
                    $fail(__('Trigger data values may not be longer than :max characters.', ['max' => self::MAX_DATA_VALUE_LENGTH]));
                }
            }],
        ];
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge([
                'email' => Str::of($email)->trim()->lower()->toString(),
            ]);
        }
    }
}
