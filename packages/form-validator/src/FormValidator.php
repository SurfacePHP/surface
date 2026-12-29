<?php

declare(strict_types=1);

namespace Surface\FormValidator;

use InvalidArgumentException;

final class FormValidator
{
    /** Return all failed rule names by field; optional empty fields are skipped. */
    public static function errors(array $values, array $schema): array
    {
        $errors = [];
        foreach ($schema as $field => $rules) {
            if (!is_array($rules) || !array_is_list($rules) || !array_all($rules, static fn($rule) => is_string($rule))) {
                throw new InvalidArgumentException('Expected a list of rules');
            }
            $value = $values[$field] ?? null;
            $empty = $value === null || $value === [] || (is_string($value) && trim($value) === '');
            foreach ($rules as $rule) {
                [$type, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $valid = match ($type) {
                    'required', 'integer', 'email', 'accepted' => $arg === null,
                    'min', 'max' => $arg !== null && preg_match('/^\d{1,9}$/D', $arg),
                    'same' => $arg !== null && $arg !== '',
                    default => false,
                };
                if (!$valid) {
                    throw new InvalidArgumentException("Invalid rule: $rule");
                }
                if ($empty && $type !== 'required' && $type !== 'accepted') {
                    continue;
                }
                $ok = match ($type) {
                    'required' => !$empty,
                    'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/D', $value)),
                    'accepted' => in_array($value, [true, 1, '1', 'on'], true),
                    'email' => is_string($value) && preg_match('/^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/uD', $value),
                    'same' => $value === ($values[$arg] ?? null),
                    'min', 'max' => is_string($value) && ($n = preg_match_all('/./us', $value)) !== false
                        && ($type === 'min' ? $n >= (int) $arg : $n <= (int) $arg),
                };
                if (!$ok) {
                    $errors[$field][] = $type;
                }
            }
        }
        return $errors;
    }
}
