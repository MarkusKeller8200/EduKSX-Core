<?php

namespace EduKSX\Core\Testing;

use EduKSX\Core\Eloquent\BelongsToOrganization;
use FilesystemIterator;
use Illuminate\Database\Eloquent\Model;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Prüft im Modul, dass kein Code an der Trennung der Organisationen vorbeiliest ({@see BelongsToOrganization}, #592):
 *
 *     use AssertsOrganizationScope;
 *
 *     public function test_organisationen_bleiben_getrennt(): void
 *     {
 *         $this->assertOrganizationScope(
 *             across: ['app/Console/PruneTerms.php' => 'Löschen nach Frist, ohne Bezug zu einer Schule'],
 *             without: [Setting::class => 'gilt für die ganze Installation'],
 *         );
 *     }
 *
 * - Jedes Modell, dessen Tabelle `organization_id` hat, verwendet den Trait, sonst steht es begründet in `without`.
 * - Der Filter wird nirgends von Hand entfernt; jede Datei mit `acrossOrganizations()` steht begründet in `across`.
 * - Veraltete Einträge fallen auf. Zugriffe mit `DB::table()` sieht die Prüfung nicht.
 *
 * @experimental
 */
trait AssertsOrganizationScope
{
    /**
     * @param  array<string, string>  $across  Datei ab dem Modulordner → Grund
     * @param  array<class-string<Model>, string>  $without  Modell → Grund
     * @param  string|null  $root  Modulordner, Vorgabe `base_path()`
     * @param  list<string>  $folders  Ordner mit Code
     */
    public function assertOrganizationScope(array $across = [], array $without = [], ?string $root = null, array $folders = ['app']): void
    {
        $root = rtrim($root ?? base_path(), '/');
        $manual = $named = $models = [];
        foreach ($folders as $folder) {
            foreach ($this->scopeFiles($root.'/'.$folder) as $path) {
                $file = substr($path, strlen($root) + 1);
                $code = $this->scopeCode($path);
                if (preg_match('/(->|::)(newQueryWithoutScopes?|newModelQuery|withoutGlobalScopesExcept)\(|withoutGlobalScopes\(\)|withoutGlobalScopes?\([^)]*[\'"]organization[\'"]/i', $code) === 1) {
                    $manual[] = $file;
                }
                if (preg_match('/(->|::)acrossOrganizations\(/i', $code) === 1) {
                    $named[] = $file;
                }
                $model = $this->scopeModel($code);
                if ($model !== null) {
                    $models[] = $model;
                }
            }
        }
        $this->assertNotSame([], $models, 'Trennung der Organisationen: keine Modelle mit organization_id gefunden. Stimmt der Ordner?');
        $this->assertSame([], $manual, 'Der Filter der Organisation wird von Hand entfernt: inOrganization() oder acrossOrganizations() verwenden.');
        $this->assertSame([], array_values(array_diff($named, array_keys($across))), 'acrossOrganizations() ohne Begründung: Datei mit Grund in `across` angeben.');
        $this->assertSame([], array_values(array_diff(array_keys($across), $named)), 'Einträge in `across` ohne acrossOrganizations(): entfernen.');
        $open = array_values(array_filter($models, fn (string $model): bool => ! in_array(BelongsToOrganization::class, class_uses_recursive($model), true)));
        $this->assertSame([], array_values(array_diff($open, array_keys($without))), 'Modelle mit organization_id ohne BelongsToOrganization: Trait verwenden oder in `without` begründen.');
        $this->assertSame([], array_values(array_diff(array_keys($without), $open)), 'Einträge in `without` ohne Anlass: entfernen.');
        $this->assertSame([], array_keys(array_filter([...$across, ...$without], fn (string $reason): bool => trim($reason) === '')), 'Ein Grund fehlt.');
    }

    /** @return list<string> */
    private function scopeFiles(string $folder): array
    {
        if (! is_dir($folder)) {
            return [];
        }
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** Code ohne Kommentare und Leerraum vor Klammern. */
    private function scopeCode(string $path): string
    {
        $code = '';
        foreach (PhpToken::tokenize((string) file_get_contents($path)) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : ($token->is(T_WHITESPACE) ? ' ' : $token->text);
        }

        return (string) preg_replace(['/\s*(->|::)\s*/', '/\s*\(\s*/', '/\?->/'], ['$1', '(', '->'], $code);
    }

    /** @return class-string<Model>|null Modell, dessen Tabelle `organization_id` hat */
    private function scopeModel(string $code): ?string
    {
        if (preg_match('/\bnamespace ([\w\\\\]+) ?;/', $code, $space) !== 1 || preg_match('/\bclass (\w+)/', $code, $name) !== 1) {
            return null;
        }
        $class = $space[1].'\\'.$name[1];
        if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            return null;
        }
        $model = new $class;

        return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'organization_id') ? $class : null;
    }
}
