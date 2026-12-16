<?php

declare(strict_types=1);

namespace App\Mcp;

use Illuminate\Support\Str;

/**
 * Trims the `body` schema of an MCP tool the way the tool list shows it: each
 * field directly under the body keeps its own keywords, but what is nested
 * below it (`properties` and `required`) is replaced by a hint with the names
 * of the removed fields, and every description is listed up to its first
 * blank line (where the author's `<!-- more -->` marker was). The full schema
 * stays available through the lookup tool and the resource the pointer names.
 */
final readonly class LeanSchema
{
    public const string PLACEHOLDER = 'The JSON request body.';

    /**
     * The line a rule's PHPDoc puts between the part of its description the tool list shows and the rest.
     */
    public const string MARKER = '<!-- more -->';

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function lean(string $tool, array $body): array
    {
        $properties = $body['properties'] ?? null;

        if (! is_array($properties)) {
            return $body;
        }

        $changed = false;

        foreach ($properties as $name => $field) {
            if (! is_array($field)) {
                continue;
            }

            $trimmed = $this->trim($field);

            if ($trimmed === $field) {
                continue;
            }

            $changed = true;
            $hint = $this->hint($field);

            if ($hint !== null) {
                $description = $trimmed['description'] ?? null;
                $trimmed['description'] = is_string($description) && $description !== '' ? $description.' '.$hint : $hint;
            }

            $properties[$name] = $trimmed;
        }

        $description = $body['description'] ?? null;

        if (is_string($description) && ($listed = $this->listed($description)) !== $description) {
            $changed = true;
            $description = $listed;
        }

        if (! $changed) {
            return $body;
        }

        $body['description'] = is_string($description) && $description !== '' && $description !== self::PLACEHOLDER
            ? $description.' '.self::pointer($tool)
            : self::pointer($tool);
        $body['properties'] = $properties;

        return $body;
    }

    public static function pointer(string $tool): string
    {
        return 'Nested fields are listed by name only (`*` marks a required one) and long descriptions by their first part: read the full schema from the resource `homechecker://schema/tools/'.$tool.'`.';
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private function trim(array $schema): array
    {
        if (isset($schema['properties'])) {
            // These only make sense next to the listed fields: left behind they
            // would forbid or count fields the schema no longer names.
            unset($schema['patternProperties'], $schema['minProperties'], $schema['maxProperties'], $schema['dependentRequired']);

            if (($schema['additionalProperties'] ?? null) === false) {
                unset($schema['additionalProperties']);
            }
        }

        unset($schema['properties'], $schema['required']);

        if (is_string($schema['description'] ?? null)) {
            $schema['description'] = $this->listed($schema['description']);

            if ($schema['description'] === '') {
                unset($schema['description']);
            }
        }

        foreach (['items', 'additionalProperties'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $schema[$keyword] = $this->trim($schema[$keyword]);
            }
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                foreach ($schema[$keyword] as $index => $member) {
                    if (is_array($member)) {
                        $schema[$keyword][$index] = $this->trim($member);
                    }
                }
            }
        }

        return $schema;
    }

    /**
     * The part of a description the tool list shows: the text before its first blank line.
     */
    private function listed(string $description): string
    {
        return str_contains($description, "\n\n") ? mb_trim(Str::before($description, "\n\n")) : $description;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    private function hint(array $schema): ?string
    {
        $found = $this->firstProperties($schema);

        if ($found === null) {
            return null;
        }

        [$properties, $required] = $found;
        $names = [];

        foreach (array_keys($properties) as $name) {
            $names[] = in_array($name, $required, true) ? $name.'*' : (string) $name;
        }

        return 'Fields: '.implode(', ', $names).'.';
    }

    /**
     * The first `properties` found in the field itself, its `items`, its
     * `anyOf` and `oneOf` members, then its `additionalProperties`, each
     * searched the same way.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>}|null
     */
    private function firstProperties(array $schema): ?array
    {
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            $required = $schema['required'] ?? [];

            return [$schema['properties'], is_array($required) ? $required : []];
        }

        $candidates = [$schema['items'] ?? null];

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                array_push($candidates, ...array_values($schema[$keyword]));
            }
        }

        $candidates[] = $schema['additionalProperties'] ?? null;

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && ($found = $this->firstProperties($candidate)) !== null) {
                return $found;
            }
        }

        return null;
    }
}
