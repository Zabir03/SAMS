<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\ValidationException;

/**
 * Rule-based input validation.
 *
 * Runs BEFORE anything reaches a service, so a service can assume its input is
 * shaped correctly and spend its attention on business rules instead.
 *
 * Rules are declared per field as a pipe string:
 *   'admission_no' => 'required|string|max:30'
 *   'dob'          => 'nullable|date|before:today'
 *   'status'       => 'required|in:present,absent,leave,half_day,late'
 */
final class Validator
{
    /** @var array<string,array<string>> */
    private array $errors = [];
    private array $validated = [];

    public function __construct(
        private readonly array $data,
        private readonly array $rules,
        private readonly array $messages = [],
    ) {}

    public static function make(array $data, array $rules, array $messages = []): self
    {
        return new self($data, $rules, $messages);
    }

    /**
     * Validate and return only the validated fields.
     *
     * Returning ONLY validated data — never the original array — means an
     * unexpected field in the request body cannot travel past this point. It is
     * the second layer of mass-assignment defence, after $fillable.
     *
     * @throws ValidationException
     */
    public function validate(): array
    {
        foreach ($this->rules as $field => $ruleString) {
            $rules = is_array($ruleString) ? $ruleString : explode('|', $ruleString);
            $value = $this->data[$field] ?? null;

            $isNullable = in_array('nullable', $rules, true);
            $isRequired = in_array('required', $rules, true);

            if ($value === null || $value === '') {
                if ($isRequired) {
                    $this->fail($field, 'required', 'The :field field is required.');
                } elseif ($isNullable || !$isRequired) {
                    $this->validated[$field] = $isNullable ? null : ($this->data[$field] ?? null);
                }

                continue;
            }

            foreach ($rules as $rule) {
                if (in_array($rule, ['required', 'nullable'], true)) {
                    continue;
                }

                [$name, $parameter] = array_pad(explode(':', $rule, 2), 2, null);
                $this->apply($field, $name, $parameter, $value);
            }

            $this->validated[$field] = $value;
        }

        if ($this->errors !== []) {
            throw (new ValidationException('The given data was invalid.'))->withErrors($this->errors);
        }

        return $this->validated;
    }

    public function fails(): bool
    {
        try {
            $this->validate();

            return false;
        } catch (ValidationException) {
            return true;
        }
    }

    private function apply(string $field, string $rule, ?string $parameter, mixed $value): void
    {
        match ($rule) {
            'string' => is_string($value)
                ?: $this->fail($field, $rule, 'The :field must be text.'),

            'int', 'integer' => filter_var($value, FILTER_VALIDATE_INT) !== false
                ?: $this->fail($field, $rule, 'The :field must be a whole number.'),

            'numeric' => is_numeric($value)
                ?: $this->fail($field, $rule, 'The :field must be a number.'),

            'bool', 'boolean' => in_array($value, [true, false, 0, 1, '0', '1'], true)
                ?: $this->fail($field, $rule, 'The :field must be true or false.'),

            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                ?: $this->fail($field, $rule, 'The :field must be a valid email address.'),

            'array' => is_array($value)
                ?: $this->fail($field, $rule, 'The :field must be a list.'),

            'min' => $this->checkMin($field, $value, (float) $parameter),
            'max' => $this->checkMax($field, $value, (float) $parameter),

            'in' => in_array((string) $value, explode(',', (string) $parameter), true)
                ?: $this->fail($field, $rule, 'The :field must be one of: ' . str_replace(',', ', ', (string) $parameter) . '.'),

            'date' => strtotime((string) $value) !== false
                ?: $this->fail($field, $rule, 'The :field must be a valid date.'),

            'date_format' => \DateTime::createFromFormat((string) $parameter, (string) $value) !== false
                ?: $this->fail($field, $rule, 'The :field must match the format ' . $parameter . '.'),

            'before' => strtotime((string) $value) < strtotime((string) $parameter)
                ?: $this->fail($field, $rule, 'The :field must be before ' . $parameter . '.'),

            'after' => strtotime((string) $value) > strtotime((string) $parameter)
                ?: $this->fail($field, $rule, 'The :field must be after ' . $parameter . '.'),

            'uid' => \App\Support\Uid::isValid((string) $value)
                ?: $this->fail($field, $rule, 'The :field is not a valid identifier.'),

            'regex' => preg_match((string) $parameter, (string) $value) === 1
                ?: $this->fail($field, $rule, 'The :field format is invalid.'),

            // An unknown rule is a PROGRAMMING error, not a user error. Failing
            // loudly here prevents a typo like 'requird' from silently
            // validating nothing at all.
            default => throw new \LogicException("Unknown validation rule '{$rule}' on field '{$field}'."),
        };
    }

    private function checkMin(string $field, mixed $value, float $min): bool
    {
        $length = is_numeric($value) ? (float) $value : mb_strlen((string) $value);

        if ($length < $min) {
            $this->fail($field, 'min', is_numeric($value)
                ? "The :field must be at least {$min}."
                : "The :field must be at least {$min} characters.");

            return false;
        }

        return true;
    }

    private function checkMax(string $field, mixed $value, float $max): bool
    {
        $length = is_numeric($value) ? (float) $value : mb_strlen((string) $value);

        if ($length > $max) {
            $this->fail($field, 'max', is_numeric($value)
                ? "The :field may not be greater than {$max}."
                : "The :field may not be longer than {$max} characters.");

            return false;
        }

        return true;
    }

    private function fail(string $field, string $rule, string $default): bool
    {
        $message = $this->messages["{$field}.{$rule}"] ?? $this->messages[$field] ?? $default;

        $this->errors[$field][] = str_replace(
            ':field',
            str_replace('_', ' ', $field),
            $message
        );

        return false;
    }
}
