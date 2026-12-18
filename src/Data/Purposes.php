<?php

namespace EduKSX\Core\Data;

/**
 * Hilfen für den Zweck je Tabelle (DB-Standard B9, API-Standard C9). Die Zwecke selbst (Rechtsgrundlage, Betroffene,
 * Empfänger, Löschfrist) legt das Modul fest, z. B. im AppServiceProvider:
 *
 *     Purposes::define([
 *         'directory' => [
 *             'purpose' => '…', 'basis' => '…', 'scope' => 'global', 'subjects' => '…', 'recipients' => '…',
 *             'retention' => '…', 'tables' => ['terms', 'categories'], 'operations' => ['listTerms'],
 *         ],
 *     ]);
 *
 * Core liefert nur Festlegen, Nachschlagen und die höchste Datenklasse je Tabelle; das Verzeichnis der Bearbeitungen
 * bleibt im Modul. Jede Tabelle (ohne `DataClasses::FRAMEWORK`) gehört zu genau einem Zweck.
 *
 * @experimental seit #187, Umfang mit dem Glossary abgeglichen
 */
final class Purposes
{
    /** Pflichtfelder eines Zwecks. */
    public const FIELDS = ['purpose', 'basis', 'scope', 'subjects', 'recipients', 'retention', 'tables', 'operations'];

    /**
     * @var array<string, array{
     *     purpose: string, basis: string, scope: string, subjects: string, recipients: string, retention: string,
     *     tables: list<string>, operations: list<string>
     * }>
     */
    private static array $map = [];

    /**
     * Zwecke festlegen bzw. ergänzen (ein späterer Aufruf ersetzt den Zweck mit gleichem Schlüssel).
     *
     * @param  array<string, array<string, mixed>>  $map
     */
    public static function define(array $map): void
    {
        foreach ($map as $key => $purpose) {
            $missing = array_values(array_diff(self::FIELDS, array_keys($purpose)));
            if ($missing !== []) {
                throw new \InvalidArgumentException("Zweck «{$key}»: Angaben fehlen: ".implode(', ', $missing));
            }
            self::$map[$key] = [
                'purpose' => (string) $purpose['purpose'],
                'basis' => (string) $purpose['basis'],
                'scope' => (string) $purpose['scope'],
                'subjects' => (string) $purpose['subjects'],
                'recipients' => (string) $purpose['recipients'],
                'retention' => (string) $purpose['retention'],
                'tables' => array_values($purpose['tables']),
                'operations' => array_values($purpose['operations']),
            ];
        }
    }

    /** Nur für Tests: alle Zwecke entfernen. */
    public static function reset(): void
    {
        self::$map = [];
    }

    /** @return array<string, array{purpose: string, basis: string, scope: string, subjects: string, recipients: string, retention: string, tables: list<string>, operations: list<string>}> */
    public static function map(): array
    {
        return self::$map;
    }

    /** Zweck einer Tabelle (Schlüssel); null, wenn keiner festgelegt ist. */
    public static function of(string $table): ?string
    {
        foreach (self::$map as $key => $purpose) {
            if (in_array($table, $purpose['tables'], true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Tabellen ohne Zweck und Tabellen mit mehr als einem Zweck (ohne Framework-Tabellen).
     *
     * @param  list<string>  $tables  vorhandene Tabellen, z. B. aus Schema::getTables()
     * @return array{missing: list<string>, duplicate: list<string>}
     */
    public static function problems(array $tables): array
    {
        $count = [];
        foreach (self::$map as $purpose) {
            foreach ($purpose['tables'] as $table) {
                $count[$table] = ($count[$table] ?? 0) + 1;
            }
        }
        $missing = [];
        foreach ($tables as $table) {
            if (! in_array($table, DataClasses::FRAMEWORK, true) && ! str_starts_with($table, 'sqlite_') && ! isset($count[$table])) {
                $missing[] = $table;
            }
        }

        return [
            'missing' => $missing,
            'duplicate' => array_keys(array_filter($count, fn (int $n): bool => $n > 1)),
        ];
    }

    /** Höchste Datenklasse der Spalten einer Tabelle (Public, wenn keine bekannt). */
    public static function highestClass(string $table): DataClass
    {
        $order = [DataClass::Public, DataClass::Internal, DataClass::Personal, DataClass::Sensitive, DataClass::Secret];
        $max = 0;
        foreach (DataClasses::map()[$table] ?? [] as $class) {
            $max = max($max, (int) array_search($class, $order, true));
        }

        return $order[$max];
    }
}
