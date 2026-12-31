<?php

namespace EduKSX\Core\Console;

use Illuminate\Filesystem\Filesystem;

/**
 * Anpassungen an den Dateien eines neuen Laravel-Projekts, damit der Konformitätstest ohne Handarbeit grün ist (#567,
 * KONZEPT-MODULVORLAGE §4.4a). Ersetzt wird nur Text, der noch genau so dasteht, wie Laravel ihn anlegt; sonst nennt
 * {@see ModuleInitCommand} den Schritt für die Arbeit von Hand.
 *
 * @internal
 */
final class ModuleSetup
{
    private const USERS = 'database/migrations/0001_01_01_000000_create_users_table.php';

    /** Migrationen eines neuen Laravel-Projekts; jede weitere bedeutet, dass das Modul schon eigene Tabellen hat. */
    private const LARAVEL_MIGRATIONS = ['0001_01_01_000000_create_users_table.php', '0001_01_01_000001_create_cache_table.php', '0001_01_01_000002_create_jobs_table.php'];

    /**
     * Nur bei einem neuen Projekt werden Tabelle, Modell und Einstellungen vorbereitet. In einem bestehenden Modul bleibt die
     * Tabelle `users` unberührt: Eine geänderte Migration passt dort nicht mehr zur Datenbank.
     */
    public static function isNew(Filesystem $files, string $base): bool
    {
        $folder = $base.'/database/migrations';
        $names = $files->isDirectory($folder) ? array_map(fn ($file): string => $file->getFilename(), $files->files($folder)) : [];

        return in_array(basename(self::USERS), $names, true) && array_diff($names, self::LARAVEL_MIGRATIONS) === [];
    }

    /**
     * Schritte je Datei. `done`: Text, an dem eine erledigte Anpassung zu erkennen ist; `edits`: Suche → Ersatz, alle oder keine.
     *
     * @return list<array{file: string, done: string, edits: array<string, string>, manual: string}>
     */
    public static function steps(bool $new): array
    {
        $steps = [
            [
                'file' => 'bootstrap/app.php',
                'done' => 'Problem::register(',
                'edits' => [
                    "->withExceptions(function (Exceptions \$exceptions): void {\n" => "->withExceptions(function (Exceptions \$exceptions): void {\n        Problem::register(\$exceptions);   // Fehler der API als problem+json (API-Standard A6)\n",
                    "<?php\n\nuse " => "<?php\n\nuse EduKSX\\Core\\Http\\Problem;\nuse ",
                ],
                'manual' => 'in withExceptions() \\EduKSX\\Core\\Http\\Problem::register($exceptions) aufrufen',
            ],
            [
                'file' => 'config/logging.php',
                'done' => 'UseEduksxFormat',
                'edits' => [
                    "        'stack' => [\n            'driver' => 'stack',\n" => "        'stack' => [\n            'driver' => 'stack',\n            'tap' => [UseEduksxFormat::class],   // JSON mit Maskierung (KONZEPT-PROTOKOLLIERUNG §6)\n",
                    "<?php\n\nuse " => "<?php\n\nuse EduKSX\\Core\\Logging\\UseEduksxFormat;\nuse ",
                ],
                'manual' => "am Kanal «stack» 'tap' => [\\EduKSX\\Core\\Logging\\UseEduksxFormat::class] ergänzen",
            ],
        ];
        if (! $new) {
            return $steps;
        }

        return [...$steps,
            [
                'file' => self::USERS,
                'done' => "StrictSchema::harden('users')",
                'edits' => [
                    "            \$table->id();\n            \$table->string('name');\n" => "            \$table->uuid('id')->primary();\n            \$table->string('name');\n",
                    "            \$table->rememberToken();\n            \$table->timestamps();\n        });\n" => "            \$table->rememberToken();\n            \$table->timestamps();\n            \$table->uuid('created_by_id')->nullable();\n            \$table->uuid('updated_by_id')->nullable();\n            \$table->unsignedInteger('lock_version')->default(1);\n        });\n        StrictSchema::harden('users');   // DB-Standard A4\n",
                    "\$table->foreignId('user_id')" => "\$table->foreignUuid('user_id')",
                    "<?php\n\nuse " => "<?php\n\nuse EduKSX\\Core\\Database\\StrictSchema;\nuse ",
                ],
                'manual' => "Tabelle «users» mit UUID, created_by_id, updated_by_id und lock_version anlegen, danach StrictSchema::harden('users') aufrufen",
            ],
            [
                'file' => 'app/Models/User.php',
                'done' => 'HasUuids',
                'edits' => [
                    "    use HasFactory, Notifiable;\n" => "    use HasFactory, HasUuids, Notifiable;\n",
                    "use Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\n" => "use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\n",
                ],
                'manual' => 'Trait HasUuids im Modell User ergänzen',
            ],
            [
                'file' => 'bootstrap/providers.php',
                'done' => 'EduksxServiceProvider::class',
                'edits' => [
                    "use App\\Providers\\AppServiceProvider;\n" => "use App\\Providers\\AppServiceProvider;\nuse App\\Providers\\EduksxServiceProvider;\n",
                    "    AppServiceProvider::class,\n" => "    AppServiceProvider::class,\n    EduksxServiceProvider::class,\n",
                ],
                'manual' => 'App\\Providers\\EduksxServiceProvider::class eintragen',
            ],
        ];
    }

    /**
     * Neuer Inhalt; null, wenn eine Stelle nicht genau einmal vorkommt (dann ändert sich nichts).
     *
     * @param  array<string, string>  $edits
     */
    public static function apply(string $content, array $edits): ?string
    {
        foreach ($edits as $search => $replace) {
            if (substr_count($content, $search) !== 1) {
                return null;
            }
            $content = str_replace($search, $replace, $content);
        }

        return $content;
    }
}
