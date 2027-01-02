<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Settings\SettingDefinition;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Settings\SettingSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Seite «Einstellungen» (A6, E2-6, E2-7; #679) zu {@see Settings}. Einstellungen gelten für die ganze Instanz: Bei mehreren Organisationen
 * sieht und ändert sie nur der Betrieb. Geheimnisse erscheinen nur als «gesetzt», Werte aus der Umgebung sind gesperrt.
 *
 * @internal
 */
final class SettingsPage extends PageContent
{
    /** Typen, deren Wert keine Angaben zu Personen enthält; nur sie stehen im Verlauf und bei gesperrten Einstellungen mit Wert. */
    private const PLAIN = ['bool', 'int', 'choice'];

    private const CHANGES = 50;

    public static function steps(): array
    {
        return ['save', 'secret'];
    }

    public function data(Request $request): array
    {
        $settings = app(Settings::class);
        $items = [];
        foreach ($settings->definitions() as $key => $definition) {
            $locked = $settings->locked($key);
            $secret = $definition->type === 'secret';
            $items[] = [
                'key' => $key,
                'group' => $definition->group,
                'type' => $definition->type,
                'label' => $definition->label,
                'hint' => $definition->hint,
                'options' => $definition->options,
                'min' => $definition->min,
                'max' => $definition->max,
                'unit' => $definition->unit,
                'source' => $settings->source($key)->value,
                'locked_by' => $locked,
                // Werte der Umgebung zeigt nur «Umgebungsvariablen» mit eigenem Recht (ADS11); ein Schalter bleibt hier lesbar
                'value' => $secret || ($locked !== null && ! in_array($definition->type, self::PLAIN, true)) ? null : $settings->get($key),
                'set' => $secret ? $settings->source($key) !== SettingSource::Default : null,
            ];
        }

        return ['settings' => ['items' => $items, 'changes' => self::changes($settings)]];
    }

    public function step(Request $request, string $step): ?array
    {
        $settings = app(Settings::class);
        $actor = self::account($request);
        $actor = Str::isUuid($actor) ? $actor : null;
        if ($step === 'secret') {
            $definition = self::definition($settings, $request->input('key'));
            $value = $request->input('value');
            try {
                $settings->setSecret($definition->key, is_string($value) ? $value : null, $actor);
            } catch (InvalidArgumentException $e) {
                self::deny('value', $e->getMessage());
            }

            return null;
        }
        $values = $request->input('values');
        if (! is_array($values) || $values === []) {
            self::deny('values', (string) __('eduksx::admin.not_possible'));
        }
        foreach ($values as $key => $value) {
            $definition = self::definition($settings, $key);
            if ($definition->type === 'secret' || $settings->locked($definition->key) !== null) {
                self::deny('values', (string) __('eduksx::admin.not_possible'));
            }
            try {
                $definition->validate($value);
            } catch (InvalidArgumentException $e) {
                self::deny('values', $e->getMessage());
            }
        }

        return ['changed' => $settings->set($values, $actor)];
    }

    private static function definition(Settings $settings, mixed $key): SettingDefinition
    {
        $definition = is_string($key) ? $settings->definitions()[$key] ?? null : null;
        if ($definition === null) {
            self::deny('key', (string) __('eduksx::admin.not_possible'));
        }

        return $definition;
    }

    /**
     * Letzte Änderungen mit fester Feldliste (E2-7): Texte und Adressen nur als «geändert».
     *
     * @return list<array<string, mixed>>
     */
    private static function changes(Settings $settings): array
    {
        if (! Schema::hasTable(DataChanges::table())) {
            return [];
        }
        $definitions = $settings->definitions();
        $out = [];
        foreach (DB::table(DataChanges::table())->where('subject_type', 'settings')->orderByDesc('id')->limit(self::CHANGES)->get(['subject_id', 'changes', 'actor_id', 'occurred_at']) as $row) {
            $definition = $definitions[(string) $row->subject_id] ?? null;
            $change = is_string($row->changes) ? json_decode($row->changes, true) : null;
            $change = is_array($change) && is_array($change['value'] ?? null) ? $change['value'] : [];
            $shown = $definition !== null && in_array($definition->type, [...self::PLAIN, 'secret'], true);
            $out[] = [
                'key' => (string) $row->subject_id,
                'label' => $definition?->label,
                'account_id' => $row->actor_id,
                'at' => str_replace(' ', 'T', (string) $row->occurred_at).'Z',
                'old' => $shown ? $change['old'] ?? null : null,
                'new' => $shown ? $change['new'] ?? null : null,
            ];
        }

        return $out;
    }
}
