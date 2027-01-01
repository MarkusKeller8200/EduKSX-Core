<?php

/**
 * Übersicht, welches Modul welche Version von eduksx/core nutzt (#140). Liste der Module: .github/module.json.
 * Liest je Modul composer.json (Versionsangabe) und composer.lock (gesperrte Version) aus dem Standardzweig und
 * vergleicht mit der neuesten Core-Version (höchster Tag vX.Y.Z, sonst VERSION). Ausgabe als Markdown-Tabelle; der
 * Workflow module-versionen.yml schreibt sie in die Zusammenfassung des Laufs. Bricht nie wegen eines Moduls ab:
 * Was sich nicht lesen lässt, steht als «unbekannt» in der Tabelle.
 *
 *   php bin/module-versionen.php
 *
 * Optionen für Tests: --module=<Datei> --quelle=<Vorlage mit {repo} und {datei}> --neueste=<X.Y.Z>
 * Vorgabe für --quelle: https://raw.githubusercontent.com/{repo}/HEAD/{datei} (öffentliche Repos, ohne Token).
 */
$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(module|quelle|neueste)=(.+)$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
    }
}
$root = dirname(__DIR__);
$quelle = $options['quelle'] ?? 'https://raw.githubusercontent.com/{repo}/HEAD/{datei}';

/** @var array{module?: list<array{repo: string, inhalt?: string}>} $liste */
$liste = json_decode((string) file_get_contents($options['module'] ?? $root.'/.github/module.json'), true);
$neueste = $options['neueste'] ?? neuesteVersion($root);

$zeilen = [
    '## Module mit eduksx/core',
    '',
    'Neueste Core-Version: **'.($neueste ?? 'unbekannt').'**',
    '',
    '| Modul | Versionsangabe | Gesperrt | Stand |',
    '|---|---|---|---|',
];
$veraltet = 0;
foreach ($liste['module'] ?? [] as $modul) {
    $repo = $modul['repo'];
    $json = lesen($quelle, $repo, 'composer.json');
    $lock = lesen($quelle, $repo, 'composer.lock');
    $angabe = is_array($json) && is_string($json['require']['eduksx/core'] ?? null) ? $json['require']['eduksx/core'] : null;
    $gesperrt = is_array($lock) ? gesperrteVersion($lock) : null;
    $stand = stand($gesperrt, $neueste);
    if ($stand !== 'aktuell' && $stand !== 'unbekannt') {
        $veraltet++;
    }
    $zeilen[] = sprintf(
        '| [%s](https://github.com/%s) | %s | %s | %s |',
        basename($repo),
        $repo,
        $angabe !== null ? '`'.$angabe.'`' : 'unbekannt',
        $gesperrt ?? 'unbekannt',
        $stand,
    );
}
$zeilen[] = '';
$zeilen[] = $veraltet === 0
    ? 'Alle Module mit bekanntem Stand nutzen die neueste Core-Version.'
    : "{$veraltet} Modul(e) liegen zurück. Das Update kommt als Pull Request im Modul (Dependabot) und wird dort gemergt.";

echo implode("\n", $zeilen)."\n";

/** @return array<string, mixed>|null */
function lesen(string $quelle, string $repo, string $datei): ?array
{
    $pfad = str_replace(['{repo}', '{datei}'], [$repo, $datei], $quelle);
    $inhalt = @file_get_contents($pfad, false, stream_context_create(['http' => ['timeout' => 20]]));
    if ($inhalt === false) {
        return null;
    }
    $daten = json_decode($inhalt, true);

    return is_array($daten) ? $daten : null;
}

/** @param array<string, mixed> $lock */
function gesperrteVersion(array $lock): ?string
{
    foreach (['packages', 'packages-dev'] as $gruppe) {
        foreach ((array) ($lock[$gruppe] ?? []) as $paket) {
            if (is_array($paket) && ($paket['name'] ?? null) === 'eduksx/core' && is_string($paket['version'] ?? null)) {
                return ltrim($paket['version'], 'v');
            }
        }
    }

    return null;
}

function stand(?string $gesperrt, ?string $neueste): string
{
    if ($gesperrt === null || $neueste === null || preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $gesperrt) !== 1) {
        return 'unbekannt';
    }
    if (version_compare($gesperrt, $neueste, '>=')) {
        return 'aktuell';
    }
    [$a, $b] = [explode('.', $gesperrt), explode('.', $neueste)];
    if (array_slice($a, 0, 2) === array_slice($b, 0, 2)) {
        return 'zurück';   // nur Patch oder Vorabversion derselben Version
    }
    $abstand = $a[0] === $b[0] ? ((int) $b[1] - (int) $a[1]).' Minor' : ((int) $b[0] - (int) $a[0]).' Major';

    return "zurück ({$abstand})";
}

function neuesteVersion(string $root): ?string
{
    $tags = [];
    exec('git -C '.escapeshellarg($root).' tag -l "v*" 2>/dev/null', $tags);
    $versionen = array_values(array_filter(
        array_map(fn (string $t) => ltrim(trim($t), 'v'), $tags),
        fn (string $v) => preg_match('/^\d+\.\d+\.\d+$/', $v) === 1,
    ));
    usort($versionen, 'version_compare');
    if ($versionen !== []) {
        return end($versionen);
    }
    $datei = $root.'/VERSION';

    return is_file($datei) ? (trim((string) file_get_contents($datei)) ?: null) : null;
}
