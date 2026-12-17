<?php

namespace EduKSX\Core\Auth;

use Closure;
use EduKSX\Core\Settings\Settings;
use Illuminate\Support\Str;

/**
 * Erlaubte E-Mail-Domains für neue Konten und Einladungen (#55, Vorbild Registry `AccountAdministration`,
 * KONZEPT-ADMIN). Einstellung `accounts.allowed_domains`: Domains durch Komma getrennt, z. B. «schule.ch, ksx.ch»;
 * **leer = keine Einschränkung** (Vorgabe). Mit `EDUKSX_ALLOWED_EMAIL_DOMAINS` in der Umgebung gesperrt.
 *
 * Verglichen wird die Domain exakt (ohne Subdomains), Gross-/Kleinschreibung egal. Das Modul prüft beim Anlegen,
 * Einladen und beim Ändern der E-Mail-Adresse – in der Administration und im Befehl zum Anlegen:
 *
 *     $request->validate(['email' => ['required', 'email', AllowedDomains::rule()]]);
 *     if (! AllowedDomains::allows($email)) { $this->error(AllowedDomains::message()); return self::FAILURE; }
 *
 * @experimental
 */
final class AllowedDomains
{
    public const SETTING = 'accounts.allowed_domains';

    public const ENV = 'EDUKSX_ALLOWED_EMAIL_DOMAINS';

    /** Eine Domain mit mindestens einem Punkt, Teile aus Buchstaben, Ziffern und Bindestrich. */
    private const DOMAIN = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+';

    /** @return array<string, mixed> Definition der Einstellung */
    public static function definition(): array
    {
        return [
            'type' => 'text',
            'label' => 'Erlaubte E-Mail-Domains',
            'default' => '',
            'group' => 'accounts',
            'max' => 1000,
            'env' => self::ENV,
            'pattern' => '/^\s*'.self::DOMAIN.'(\s*,\s*'.self::DOMAIN.')*\s*$/i',
            'pattern_hint' => 'Domains durch Komma getrennt, z. B. «schule.ch, ksx.ch».',
            'hint' => 'Neue Konten und Einladungen nur mit Adressen dieser Domains (ohne Subdomains). Leer = alle.',
        ];
    }

    public static function register(Settings $settings): void
    {
        $settings->define(self::SETTING, self::definition());
    }

    /** @return list<string> erlaubte Domains, klein geschrieben; leer = alle */
    public static function list(): array
    {
        return self::parse(app(Settings::class)->string(self::SETTING));
    }

    /** @return list<string> */
    public static function parse(string $value): array
    {
        $domains = array_map(fn (string $d): string => Str::lower(trim($d)), explode(',', $value));

        return array_values(array_unique(array_filter($domains, fn (string $d): bool => $d !== '')));
    }

    /** Liegt die Adresse in einer erlaubten Domain? Ohne Liste ist jede Domain erlaubt. */
    public static function allows(string $email): bool
    {
        $domains = self::list();
        if ($domains === []) {
            return true;
        }
        $email = trim($email);
        if (! str_contains($email, '@')) {
            return false;
        }

        return in_array(Str::lower(Str::afterLast($email, '@')), $domains, true);
    }

    /** Meldung für Formular und Befehl, mit den erlaubten Domains. */
    public static function message(): string
    {
        return (string) __('eduksx::auth.domain_not_allowed', ['domains' => implode(', ', self::list())]);
    }

    /** Validierungsregel für Formulare (`email`-Feld). */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! self::allows($value)) {
                $fail(self::message());
            }
        };
    }
}
