<?php declare(strict_types=1);

namespace App\Core;

/**
 * Request validation.
 *
 * Returns ONLY the fields declared in the rules. That is what makes mass
 * assignment impossible: a `role: "SUPER_ADMIN"` smuggled into a payload never
 * reaches the service layer because it was never asked for.
 *
 * Rules: required, string, int, number, bool, email, uuid, date, in:a,b,
 * min:n, max:n, nullable, digits:n.
 */
final class Validator
{
    /**
     * @param array<string,string> $rules  field => 'required|string|max:200'
     * @return array<string,mixed>
     */
    public static function validate(array $input, array $rules): array
    {
        $clean = [];
        $errors = [];

        foreach ($rules as $field => $ruleString) {
            $parts = explode('|', $ruleString);
            $value = $input[$field] ?? null;

            $required = in_array('required', $parts, true);
            $nullable = in_array('nullable', $parts, true);

            /*
             * min/max mean length for a string and magnitude for a number, and
             * which one applies has to come from the DECLARED type — not from
             * whether the value happens to look numeric.
             *
             * The bug this fixes: a state code of "27" is numeric-looking, so
             * `string|max:2` was read as "at most the number 2" and rejected a
             * perfectly valid Maharashtra GST code.
             */
            $isNumericField = in_array('int', $parts, true) || in_array('number', $parts, true);

            $missing = $value === null || $value === '';

            if ($missing) {
                if ($required) {
                    $errors[$field] = [self::label($field) . ' is required.'];
                    continue;
                }

                // Absent and optional: omit entirely rather than write a null
                // over a column that already holds a value.
                if (!array_key_exists($field, $input)) {
                    continue;
                }

                $clean[$field] = $nullable ? null : '';
                continue;
            }

            $error = null;

            foreach ($parts as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);

                switch ($name) {
                    case 'string':
                        $value = (string) $value;
                        break;

                    case 'int':
                        if (!is_numeric($value)) {
                            $error = self::label($field) . ' must be a whole number.';
                            break 2;
                        }
                        $value = (int) $value;
                        break;

                    case 'number':
                        if (!is_numeric($value)) {
                            // The message names the field: "Expected number,
                            // received nan" tells a data-entry user nothing.
                            $error = self::label($field) . ' must be a number.';
                            break 2;
                        }
                        // Kept as a string so bcmath can use it without ever
                        // passing through a float.
                        $value = (string) $value;
                        break;

                    case 'bool':
                        $value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
                        break;

                    case 'email':
                        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                            $error = 'Enter a valid email address.';
                            break 2;
                        }
                        break;

                    case 'uuid':
                        if (!\App\Support\Uuid::isValid((string) $value)) {
                            $error = self::label($field) . ' is not a valid identifier.';
                            break 2;
                        }
                        break;

                    case 'date':
                        if (strtotime((string) $value) === false) {
                            $error = self::label($field) . ' is not a valid date.';
                            break 2;
                        }
                        break;

                    case 'in':
                        $allowed = explode(',', (string) $arg);
                        if (!in_array((string) $value, $allowed, true)) {
                            $error = self::label($field) . ' must be one of: ' . implode(', ', $allowed) . '.';
                            break 2;
                        }
                        break;

                    /*
                     * Exactly N ASCII digits, nothing else — no letters, no
                     * spaces, no dashes, no +country prefix, no leading/
                     * trailing whitespace, wrong length included. A phone
                     * number is an identifier a user later types back in at
                     * login, not a quantity, so it belongs here rather than
                     * being approximated with `int`/`min`/`max` (which permit
                     * a leading '+' or '-', decimals via `number`, and never
                     * enforce length at all).
                     */
                    case 'digits':
                        if (!preg_match('/^[0-9]{' . (int) $arg . '}$/', (string) $value)) {
                            $error = self::label($field) . " must be exactly {$arg} digits.";
                            break 2;
                        }
                        break;

                    case 'min':
                        if ($isNumericField) {
                            if ((float) $value < (float) $arg) {
                                $error = self::label($field) . " must be at least {$arg}.";
                                break 2;
                            }
                        } elseif (mb_strlen((string) $value) < (int) $arg) {
                            $error = self::label($field) . " must be at least {$arg} characters.";
                            break 2;
                        }
                        break;

                    case 'max':
                        if ($isNumericField) {
                            if ((float) $value > (float) $arg) {
                                $error = self::label($field) . " must be at most {$arg}.";
                                break 2;
                            }
                        } elseif (mb_strlen((string) $value) > (int) $arg) {
                            $error = self::label($field) . " must be at most {$arg} characters.";
                            break 2;
                        }
                        break;
                }
            }

            if ($error !== null) {
                $errors[$field] = [$error];
                continue;
            }

            $clean[$field] = $value;
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        return $clean;
    }

    /** "distributorPrice" -> "Distributor price" */
    private static function label(string $field): string
    {
        $spaced = preg_replace('/(?<!^)[A-Z]/', ' $0', $field) ?? $field;

        return ucfirst(strtolower(str_replace('_', ' ', $spaced)));
    }
}
