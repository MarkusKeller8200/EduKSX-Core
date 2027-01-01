<?php

namespace EduKSX\Core\Settings;

use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Erscheinungsbild der Schule (#597, EduKSX-Architektur KONZEPT-DESIGN §5, DS11, DS20–DS22, DS37): Die Administration gibt die
 * Vorgabe für das Fenster «Erscheinungsbild» vor und bestimmt, welche Themes zur Wahl stehen. Die Wahl der Person bleibt in
 * ihrem Browser (`eduksx:*`) und erreicht den Server nie. Keine Personendaten.
 *
 * Einschalten mit `eduksx.appearance.enabled`; eigene Vorgaben ab Werk unter `eduksx.appearance.defaults`. Die Einstellungen
 * (`appearance.*`) erscheinen dann in {@see Settings}, für die ganze Installation und nicht je Organisation.
 *
 *     'appearance' => SchoolAppearance::current(),     // Inertia: geteilte Angabe, Schlüssel wie in `@eduksx/ui`
 *     <html {{ SchoolAppearance::htmlAttributes() }}>  // schon beim ersten Zeichnen richtig
 *
 * «eduksx» und das vorgegebene Theme stehen immer zur Wahl. Lassen sich die Einstellungen nicht lesen, gelten die Vorgaben ab Werk.
 *
 * @phpstan-type Appearance array{stil: string, moduleSymbols: string, theme: string, themes: list<string>, density: string, align: string, alignInHeader: bool, reduceMotion: bool, reduceTransparency: bool}
 *
 * @experimental
 */
final class SchoolAppearance
{
    public const GROUP = 'Erscheinungsbild';

    /** Theme ohne `data-theme` in `@eduksx/ui`, immer wählbar. */
    public const BASE_THEME = 'eduksx';

    /** Schalter je wählbarem Theme: `appearance.theme_<schlüssel>`. */
    public const THEME_PREFIX = 'appearance.theme_';

    /** Mitgelieferte Themes: Schlüssel → Name wie in `@eduksx/ui`. */
    public const THEMES = ['eduksx' => 'EduKSX - Orange', 'blau' => 'EduKSX - Blau', 'violett' => 'EduKSX - Violett', 'neutral' => 'EduKSX - Neutral'];

    /** Schlüssel der Ausgabe → [Einstellung, Auswahl]. */
    private const CHOICES = [
        'stil' => ['appearance.style', ['klassisch' => 'Klassisch', 'campus' => 'Campus', 'buehne' => 'Bühne', 'clay' => 'Clay', 'glas' => 'Glas']],
        'moduleSymbols' => ['appearance.module_symbols', ['stil' => 'Wie Stil', 'klar' => 'Klar', 'campus-2d' => 'Campus 2D', 'buehne-flach' => 'Bühne', 'clay' => 'Clay']],
        'theme' => ['appearance.theme', self::THEMES],
        'density' => ['appearance.density', ['kompakt' => 'Kompakt', 'normal' => 'Normal', 'komfortabel' => 'Komfortabel']],
        'align' => ['appearance.align', ['auto' => 'Automatisch', 'center' => 'Zentriert', 'start' => 'Links']],
    ];

    /** Schlüssel der Ausgabe → Einstellung. */
    private const SWITCHES = [
        'alignInHeader' => 'appearance.align_in_header',
        'reduceMotion' => 'appearance.reduce_motion',
        'reduceTransparency' => 'appearance.reduce_transparency',
    ];

    /** Ab Werk, wie `@eduksx/ui` ohne Angaben. */
    private const FACTORY = [
        'stil' => 'klassisch', 'moduleSymbols' => 'stil', 'theme' => self::BASE_THEME, 'density' => 'normal', 'align' => 'auto',
        'alignInHeader' => false, 'reduceMotion' => false, 'reduceTransparency' => false,
    ];

    private const LABELS = [
        'stil' => ['Stil', 'Formen, Schatten und Titelschrift; Farben und Inhalt bleiben gleich. Diese und die folgenden Angaben gelten für alle, die im Fenster «Erscheinungsbild» nichts anderes gewählt haben.'],
        'moduleSymbols' => ['Modul-Symbole', '«Wie Stil» nimmt die Symbole, die zum Stil gehören.'],
        'theme' => ['Theme', 'Hell, dunkel und Kontrast wählt jede Person selbst.'],
        'density' => ['Informationsdichte', 'Kompakt wirkt nur mit Maus oder Trackpad, nicht auf Touch-Geräten.'],
        'align' => ['Ausrichtung der Seite', 'Wirkt, wenn die Seite schmaler als das Fenster ist. Automatisch: links mit Seitenleiste, sonst zentriert.'],
        'alignInHeader' => ['Ausrichtung in der Kopfzeile zeigen', 'Knöpfe zum schnellen Umschalten, nur auf breiten Fenstern.'],
        'reduceMotion' => ['Animationen reduzieren', 'Keine Übergänge und Bewegungen, zusätzlich zur Einstellung des Betriebssystems.'],
        'reduceTransparency' => ['Transparenz deaktivieren', 'Deckende Flächen statt durchscheinender, zum Beispiel hinter Dialogen.'],
    ];

    public static function enabled(): bool
    {
        return config('eduksx.appearance.enabled') === true;
    }

    /** @return list<string> alle Einstellungen in der Reihenfolge der Seite */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::CHOICES as $name => [$key]) {
            $keys[] = $key;
            if ($name === 'theme') {
                array_push($keys, ...array_map(fn (string $theme): string => self::THEME_PREFIX.$theme, self::optionalThemes()));
            }
        }

        return [...$keys, ...array_values(self::SWITCHES)];
    }

    /** @internal ruft der Core auf, wenn `eduksx.appearance.enabled` gesetzt ist */
    public static function register(Settings $settings): void
    {
        $defaults = self::defaults();
        foreach (self::CHOICES as $name => [$key, $options]) {
            $settings->define($key, self::definition($name, ['type' => 'choice', 'options' => $options, 'default' => $defaults[$name]]));
            if ($name === 'theme') {
                foreach (self::optionalThemes() as $theme) {
                    $settings->define(self::THEME_PREFIX.$theme, [
                        'type' => 'bool', 'label' => self::THEMES[$theme].' zur Wahl', 'default' => true, 'group' => self::GROUP,
                        'hint' => 'Aus: steht nicht mehr zur Wahl; wer es gewählt hatte, sieht wieder die Vorgabe. «EduKSX - Orange» und das vorgegebene Theme stehen immer zur Wahl.',
                    ]);
                }
            }
        }
        foreach (self::SWITCHES as $name => $key) {
            $settings->define($key, self::definition($name, ['type' => 'bool', 'default' => $defaults[$name]]));
        }
    }

    /**
     * Vorgabe der Schule und wählbare Themes.
     *
     * @return Appearance
     */
    public static function current(): array
    {
        $current = self::defaults();
        $themes = array_keys(self::THEMES);
        if (self::enabled()) {
            try {
                $settings = app(Settings::class);
                $read = $current;
                foreach (self::CHOICES as $name => [$key, $options]) {
                    $value = $settings->get($key);
                    $read[$name] = is_string($value) && isset($options[$value]) ? $value : $current[$name];
                }
                foreach (self::SWITCHES as $name => $key) {
                    $read[$name] = $settings->bool($key);
                }
                $offered = array_filter(self::optionalThemes(), fn (string $theme): bool => $settings->bool(self::THEME_PREFIX.$theme));
                $themes = array_values(array_filter($themes, fn (string $theme): bool => in_array($theme, [self::BASE_THEME, $read['theme'] ?? null, ...$offered], true)));
                $current = $read;
            } catch (Throwable) {
                // Einstellungen nicht lesbar: Die Vorgaben ab Werk genügen, die Seite bleibt bedienbar
                $themes = array_keys(self::THEMES);
            }
        }

        /** @var Appearance */
        return [...$current, 'themes' => $themes];
    }

    /**
     * Attribute der Vorgabe am `<html>`, mit denselben Regeln wie `applyAppearance` in `@eduksx/ui`: Der Grundwert setzt kein Attribut.
     * Eine eigene Wahl im Browser geht vor.
     */
    public static function htmlAttributes(): HtmlString
    {
        $current = self::current();
        $attributes = array_filter([
            'data-theme' => $current['theme'] === self::BASE_THEME ? null : $current['theme'],
            'data-stil' => $current['stil'] === 'klassisch' ? null : $current['stil'],
            'data-symbole' => $current['moduleSymbols'] === 'stil' ? null : $current['moduleSymbols'],
            'data-dichte' => $current['density'] === 'normal' ? null : $current['density'],
            'data-bewegung' => $current['reduceMotion'] ? 'aus' : null,
            'data-transparenz' => $current['reduceTransparency'] ? 'aus' : null,
        ]);

        return new HtmlString(implode(' ', array_map(fn (string $name, string $value): string => $name.'="'.e($value).'"', array_keys($attributes), $attributes)));
    }

    /**
     * Vorgaben ab Werk mit denen des Moduls; eine ungültige Angabe fällt weg.
     *
     * @return array<string, string|bool>
     */
    private static function defaults(): array
    {
        $defaults = self::FACTORY;
        foreach ((array) config('eduksx.appearance.defaults', []) as $name => $value) {
            if (isset(self::CHOICES[$name]) ? is_string($value) && isset(self::CHOICES[$name][1][$value]) : isset(self::SWITCHES[$name]) && is_bool($value)) {
                $defaults[$name] = $value;
            }
        }

        return $defaults;
    }

    /** @return list<string> */
    private static function optionalThemes(): array
    {
        return array_values(array_diff(array_keys(self::THEMES), [self::BASE_THEME]));
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private static function definition(string $name, array $definition): array
    {
        return [...$definition, 'label' => self::LABELS[$name][0], 'hint' => self::LABELS[$name][1], 'group' => self::GROUP];
    }
}
