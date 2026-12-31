<?php

namespace EduKSX\Core\Admin;

use EduKSX\Core\Module;
use LogicException;
use stdClass;

/**
 * Beschreibung der API des Moduls für `/api/docs`, `/api/swagger`, `/api/openapi.json` und `/api/postman.json` (Architektur API D4,
 * KONZEPT-ADMINSEITEN D3, #606). Quelle ist die OpenAPI-Datei des Moduls (`eduksx.admin_pages.pages.api.spec`).
 *
 * - Ohne Anmeldung sichtbar ist nur die Beschreibung öffentlicher Operationen (ADS13). Was mit `x-eduksx-internal: true`
 *   gekennzeichnet ist (Operation, Pfad, Tag, Parameter, Feld), entfernt der Server aus allen Ausgaben gleich, ebenso Schemas, die
 *   danach niemand mehr verwendet, und den Hinweis auf die Kennzeichnung selbst.
 * - Die vollständige Fassung verlangt das Recht der Seite.
 *
 * @experimental
 */
final class ApiDescription
{
    public const INTERNAL = 'x-eduksx-internal';

    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** Beschreibung als Objekt, damit leere Objekte `{}` bleiben. */
    public static function spec(bool $full = false): stdClass
    {
        $path = (string) config('eduksx.admin_pages.pages.api.spec');
        $spec = is_file($path) ? json_decode((string) file_get_contents($path), false) : null;
        if (! $spec instanceof stdClass) {
            throw new LogicException('Beschreibung der API nicht lesbar (eduksx.admin_pages.pages.api.spec).');
        }
        if ($full) {
            return $spec;
        }
        self::stripInternalTags($spec);
        self::strip($spec);
        foreach (['paths', 'webhooks'] as $part) {
            foreach (get_object_vars($spec->{$part} ?? new stdClass) as $name => $item) {
                if (! $item instanceof stdClass || (array_intersect(self::METHODS, array_keys(get_object_vars($item))) === [] && ! isset($item->{'$ref'}))) {
                    unset($spec->{$part}->{$name});   // nur interne Operationen
                }
            }
        }
        self::prune($spec);

        return $spec;
    }

    /**
     * Sammlung für Postman (Format 2.1), aus derselben Beschreibung erzeugt. Zugang über die Variable `token`, die leer ist.
     *
     * @return array<string, mixed>
     */
    public static function postman(bool $full = false): array
    {
        $spec = self::spec($full);
        $folders = [];
        foreach (get_object_vars($spec->paths ?? new stdClass) as $path => $item) {
            foreach (self::METHODS as $method) {
                $operation = $item->{$method} ?? null;
                if ($operation instanceof stdClass) {
                    $tag = is_array($operation->tags ?? null) ? (string) ($operation->tags[0] ?? 'Allgemein') : 'Allgemein';
                    $folders[$tag][] = self::request($spec, (string) $path, $method, $item, $operation);
                }
            }
        }

        return [
            'info' => [
                'name' => (string) ($spec->info->title ?? Module::key()),
                'description' => (string) ($spec->info->description ?? ''),
                'version' => (string) ($spec->info->version ?? ''),
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'auth' => ['type' => 'bearer', 'bearer' => [['key' => 'token', 'value' => '{{token}}', 'type' => 'string']]],
            'variable' => [
                ['key' => 'baseUrl', 'value' => rtrim((string) ($spec->servers[0]->url ?? ''), '/')],
                ['key' => 'token', 'value' => ''],
            ],
            'item' => array_map(fn (string $name, array $items): array => ['name' => $name, 'item' => $items], array_map(strval(...), array_keys($folders)), $folders),
        ];
    }

    /** @return array<string, mixed> */
    private static function request(stdClass $spec, string $path, string $method, stdClass $item, stdClass $operation): array
    {
        $query = [];
        $variables = [];
        $headers = [['key' => 'Accept', 'value' => 'application/json']];
        foreach ([...(array) ($item->parameters ?? []), ...(array) ($operation->parameters ?? [])] as $parameter) {
            $parameter = self::resolve($spec, $parameter);
            $name = (string) ($parameter->name ?? '');
            $entry = ['key' => $name, 'value' => self::text($parameter->example ?? $parameter->schema->example ?? $parameter->schema->default ?? ''), 'description' => (string) ($parameter->description ?? '')];
            match ($parameter->in ?? '') {
                'path' => $variables[$name] = $entry,
                'query' => $query[$name] = $entry + ['disabled' => ($parameter->required ?? false) !== true],
                'header' => $headers[] = $entry + ['disabled' => ($parameter->required ?? false) !== true],
                default => null,
            };
        }
        $segments = array_map(fn (string $s): string => (string) preg_replace('/^\{(.+)\}$/', ':$1', $s), explode('/', trim($path, '/')));
        $raw = '{{baseUrl}}/'.implode('/', $segments);
        $active = array_filter($query, fn (array $q): bool => ! $q['disabled']);
        $request = [
            'method' => strtoupper($method),
            'description' => (string) ($operation->description ?? ''),
            'header' => $headers,
            'url' => [
                'raw' => $raw.($active === [] ? '' : '?'.implode('&', array_map(fn (array $q): string => $q['key'].'='.rawurlencode($q['value']), $active))),
                'host' => ['{{baseUrl}}'], 'path' => $segments, 'query' => array_values($query), 'variable' => array_values($variables),
            ],
        ];
        $body = self::resolve($spec, $operation->requestBody ?? null)->content->{'application/json'} ?? null;
        if ($body instanceof stdClass) {
            $example = $body->example ?? self::example($spec, $body->schema ?? null);
            $request['header'][] = ['key' => 'Content-Type', 'value' => 'application/json'];
            $request['body'] = ['mode' => 'raw', 'raw' => (string) json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'options' => ['raw' => ['language' => 'json']]];
        }

        return ['name' => (string) ($operation->summary ?? strtoupper($method).' '.$path), 'request' => $request, 'response' => []];
    }

    /** Beispiel aus einem Schema: Beispiel, Vorgabe oder erster erlaubter Wert, sonst ein leerer Wert der Art. */
    private static function example(stdClass $spec, mixed $schema, int $depth = 0): mixed
    {
        $schema = self::resolve($spec, $schema);
        foreach (['example', 'default', 'const'] as $key) {
            if (property_exists($schema, $key)) {
                return $schema->{$key};
            }
        }
        if (is_array($schema->examples ?? null) && $schema->examples !== []) {
            return $schema->examples[0];
        }
        if (is_array($schema->enum ?? null) && $schema->enum !== []) {
            return $schema->enum[0];
        }
        $type = is_array($schema->type ?? null) ? ($schema->type[0] ?? null) : ($schema->type ?? null);
        if ($depth > 5) {
            return null;
        }
        $parts = [...(array) ($schema->allOf ?? []), ...array_slice((array) ($schema->oneOf ?? $schema->anyOf ?? []), 0, 1)];
        if ($type === 'object' || isset($schema->properties) || $parts !== []) {
            $out = new stdClass;
            foreach ($parts as $part) {
                $value = self::example($spec, $part, $depth + 1);
                if (! $value instanceof stdClass) {
                    return $value;
                }
                $out = (object) [...get_object_vars($out), ...get_object_vars($value)];
            }
            foreach (get_object_vars($schema->properties ?? new stdClass) as $name => $property) {
                $property = self::resolve($spec, $property);
                if (($property->readOnly ?? false) !== true) {
                    $out->{$name} = self::example($spec, $property, $depth + 1);
                }
            }

            return $out;
        }

        return match ($type) {
            'array' => isset($schema->items) ? [self::example($spec, $schema->items, $depth + 1)] : [],
            'integer', 'number' => 0,
            'boolean' => false,
            'string' => '',
            default => null,
        };
    }

    private static function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : (string) json_encode($value));
    }

    private static function resolve(stdClass $spec, mixed $node, int $depth = 0): stdClass
    {
        if (! $node instanceof stdClass) {
            return new stdClass;
        }
        $reference = $node->{'$ref'} ?? null;
        if (! is_string($reference) || ! str_starts_with($reference, '#/') || $depth > 10) {
            return $node;
        }
        $target = $spec;
        foreach (explode('/', substr($reference, 2)) as $part) {
            $target = $target instanceof stdClass ? ($target->{str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part))} ?? null) : null;
        }

        return self::resolve($spec, $target, $depth + 1);
    }

    /** Operationen entfernen, die zu einem als intern gekennzeichneten Tag gehören, auch ohne eigene Kennzeichnung. */
    private static function stripInternalTags(stdClass $spec): void
    {
        $internal = [];
        foreach (is_array($spec->tags ?? null) ? $spec->tags : [] as $tag) {
            if ($tag instanceof stdClass && ($tag->{self::INTERNAL} ?? false) === true && is_string($tag->name ?? null)) {
                $internal[] = $tag->name;
            }
        }
        foreach ($internal === [] ? [] : ['paths', 'webhooks'] as $section) {
            foreach (($spec->{$section} ?? null) instanceof stdClass ? get_object_vars($spec->{$section}) : [] as $item) {
                foreach ($item instanceof stdClass ? get_object_vars($item) : [] as $method => $operation) {
                    if ($operation instanceof stdClass && is_array($operation->tags ?? null) && array_intersect(array_filter($operation->tags, is_string(...)), $internal) !== []) {
                        unset($item->{$method});
                    }
                }
            }
        }
    }

    /** Alles entfernen, was als intern gekennzeichnet ist, auf jeder Ebene. */
    private static function strip(mixed $node): void
    {
        if (! $node instanceof stdClass) {
            foreach (is_array($node) ? $node : [] as $value) {
                self::strip($value);
            }

            return;
        }
        $internal = fn (mixed $value): bool => $value instanceof stdClass && ($value->{self::INTERNAL} ?? false) === true;
        if ($node->properties ?? null) {
            $gone = array_keys(array_filter(get_object_vars($node->properties), $internal));
            if ($gone !== [] && is_array($node->required ?? null)) {
                $node->required = array_values(array_diff($node->required, $gone));
            }
        }
        foreach (get_object_vars($node) as $key => $value) {
            if ($key === self::INTERNAL || $internal($value)) {
                unset($node->{$key});
            } elseif (is_array($value)) {
                $kept = array_values(array_filter($value, fn (mixed $v): bool => ! $internal($v)));
                self::strip($kept);
                $node->{$key} = $kept;
            } else {
                self::strip($value);
            }
        }
    }

    /** Bausteine (`components`) und Tags entfernen, auf die keine verbleibende Operation mehr verweist. */
    private static function prune(stdClass $spec): void
    {
        $components = $spec->components ?? null;
        $used = [];
        $tags = [];
        $walk = function (mixed $node) use (&$walk, &$used, &$tags, $components): void {
            foreach (is_array($node) ? $node : ($node instanceof stdClass ? get_object_vars($node) : []) as $key => $value) {
                if ($key === '$ref' || $key === 'mapping') {
                    foreach ($key === '$ref' ? [$value] : array_values((array) $value) as $reference) {
                        if (is_string($reference) && preg_match('~^#/components/([^/]+)/([^/]+)~', $reference, $m) === 1 && ! isset($used[$m[1]][$m[2]])) {
                            $used[$m[1]][$m[2]] = true;
                            $walk($components?->{$m[1]}->{$m[2]} ?? null);
                        }
                    }
                } elseif ($key === 'security' && is_array($value)) {
                    foreach ($value as $scheme) {
                        foreach (array_keys(is_object($scheme) ? get_object_vars($scheme) : []) as $name) {
                            $used['securitySchemes'][$name] = true;
                        }
                    }
                } else {
                    if ($key === 'tags' && is_array($value)) {
                        $tags += array_fill_keys(array_filter($value, is_string(...)), true);
                    }
                    $walk($value);
                }
            }
        };
        $walk([$spec->paths ?? null, $spec->webhooks ?? null]);
        $walk((object) ['security' => $spec->security ?? null]);
        if (is_array($spec->tags ?? null)) {
            $spec->tags = array_values(array_filter($spec->tags, fn (mixed $tag): bool => isset($tags[(string) ($tag->name ?? '')])));
        }
        if ($components instanceof stdClass) {
            foreach (get_object_vars($components) as $kind => $entries) {
                foreach ($entries instanceof stdClass ? array_keys(get_object_vars($entries)) : [] as $name) {
                    if (! isset($used[$kind][$name])) {
                        unset($entries->{$name});
                    }
                }
                if ($entries instanceof stdClass && get_object_vars($entries) === []) {
                    unset($components->{$kind});
                }
            }
        }
    }
}
