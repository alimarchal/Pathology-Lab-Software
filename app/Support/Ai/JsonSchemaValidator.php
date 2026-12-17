<?php

namespace App\Support\Ai;

/** Small JSON-Schema subset validator (type, enum, required, properties, items, min/max length/items/value). No composer dependency. */
final class JsonSchemaValidator
{
    /** @return list<string> human-readable problems, empty when valid */
    public static function validate(mixed $data, array $schema, string $path = '$'): array
    {
        $errors = [];
        $types = (array) ($schema['type'] ?? []);

        if ($types !== [] && ! self::matchesType($data, $types)) {
            return ["{$path}: expected ".implode('|', $types).', got '.self::typeOf($data)];
        }

        if (isset($schema['enum']) && ! in_array($data, $schema['enum'], true)) {
            $errors[] = "{$path}: must be one of ".implode(', ', $schema['enum']);
        }

        if (is_string($data)) {
            $len = mb_strlen($data);
            if (isset($schema['minLength']) && $len < $schema['minLength']) {
                $errors[] = "{$path}: shorter than {$schema['minLength']} characters";
            }
            if (isset($schema['maxLength']) && $len > $schema['maxLength']) {
                $errors[] = "{$path}: longer than {$schema['maxLength']} characters";
            }
        }

        if ((is_int($data) || is_float($data))) {
            if (isset($schema['minimum']) && $data < $schema['minimum']) {
                $errors[] = "{$path}: below {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $data > $schema['maximum']) {
                $errors[] = "{$path}: above {$schema['maximum']}";
            }
        }

        if (is_array($data) && array_is_list($data) && in_array('array', $types, true)) {
            if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
                $errors[] = "{$path}: needs at least {$schema['minItems']} item(s)";
            }
            if (isset($schema['maxItems']) && count($data) > $schema['maxItems']) {
                $errors[] = "{$path}: at most {$schema['maxItems']} item(s)";
            }
            if (isset($schema['items'])) {
                foreach ($data as $i => $item) {
                    $errors = array_merge($errors, self::validate($item, $schema['items'], "{$path}[{$i}]"));
                }
            }
        }

        if (is_array($data) && in_array('object', $types, true)) {
            foreach ($schema['required'] ?? [] as $key) {
                if (! array_key_exists($key, $data)) {
                    $errors[] = "{$path}: missing required \"{$key}\"";
                }
            }
            foreach ($schema['properties'] ?? [] as $key => $sub) {
                if (array_key_exists($key, $data)) {
                    $errors = array_merge($errors, self::validate($data[$key], $sub, "{$path}.{$key}"));
                }
            }
        }

        return array_slice($errors, 0, 12);
    }

    private static function matchesType(mixed $data, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'string' => is_string($data),
                'integer' => is_int($data),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                'array' => is_array($data) && ($data === [] || array_is_list($data)),
                'object' => is_array($data) && ($data === [] || ! array_is_list($data)),
                default => false,
            };

            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private static function typeOf(mixed $v): string
    {
        return match (true) {
            $v === null => 'null', is_bool($v) => 'boolean', is_int($v) => 'integer', is_float($v) => 'number', is_string($v) => 'string',
            is_array($v) => array_is_list($v) ? 'array' : 'object', default => gettype($v),
        };
    }
}
