<?php

namespace App\Ai\Clients;

/** Checks an answer against the small part of JSON schema the prompts use. */
class Schema
{
    public static function matches(mixed $value, array $schema): bool
    {
        return match ($schema['type']) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value) && array_all($value, fn ($v) => self::matches($v, $schema['items'])),
            'object' => is_array($value) && array_all($schema['required'], fn ($key) => array_key_exists($key, $value) && self::matches($value[$key], $schema['properties'][$key])),
        };
    }

    /** Short notation to schema: ['title' => 'string', 'tags' => ['string'], 'faqs' => [['q' => 'string']]] */
    public static function from(mixed $shape): array
    {
        if (is_string($shape)) {
            return ['type' => $shape];
        }
        if (array_is_list($shape)) {
            return ['type' => 'array', 'items' => self::from($shape[0])];
        }

        return ['type' => 'object', 'properties' => array_map(self::from(...), $shape), 'required' => array_keys($shape), 'additionalProperties' => false];
    }
}
