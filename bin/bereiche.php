<?php

/**
 * Schichten und Abhängigkeiten der Bereiche unter src/ (#127). Quelle der Schichten: `schicht` je Bereich in
 * tests/bausteine.php (basis → dienste → fach → einstieg). Abhängigkeiten aus den Verweisen auf `EduKSX\Core\…`.
 *
 *   php bin/bereiche.php check   Verstösse melden (Verweis auf eine höhere Schicht, Kreis); Exit 1 bei Verstössen
 *   php bin/bereiche.php json    Daten für das Schichtenbild der Kurzanleitung und die Seite «Was Core mitbringt» ausgeben
 *   php bin/bereiche.php update  dieselben Daten nach site/bereiche.json schreiben (composer bereiche)
 *
 * Optionen für Tests: --root=<Ordner mit src/> --matrix=<Datei>. `src/CoreServiceProvider.php` zählt als eigener
 * Bereich «CoreServiceProvider» in der Schicht «einstieg» (verbindet alles), auch wenn die Bausteinmatrix ihn zu «Kern»
 * zählt.
 */
const SCHICHTEN = ['basis' => 1, 'dienste' => 2, 'fach' => 3, 'einstieg' => 4];

$command = $argv[1] ?? '';
$options = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--(root|matrix)=(.+)$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
    }
}
$root = rtrim($options['root'] ?? dirname(__DIR__), '/');
/** @var array<string, array{schicht?: string|null, kurz?: string, pfade?: list<string>, angebot?: array<string, string>}> $matrix */
$matrix = require $options['matrix'] ?? $root.'/tests/bausteine.php';

// Bereiche mit Schicht und ihre Pfade
$areas = [];
$paths = [];
foreach ($matrix as $name => $entry) {
    $layer = $entry['schicht'] ?? null;
    if ($layer === null) {
        continue;
    }
    if (! isset(SCHICHTEN[$layer])) {
        fwrite(STDERR, "Bereich {$name}: unbekannte Schicht «{$layer}»\n");
        exit(2);
    }
    $areas[$name] = ['schicht' => $layer, 'kurz' => $entry['kurz'] ?? ''] + (isset($entry['angebot']) ? ['angebot' => $entry['angebot']] : []);
    foreach ($entry['pfade'] ?? ['src/'.$name.'/'] as $path) {
        $paths[$path] = $name;
    }
}
if (is_file($root.'/src/CoreServiceProvider.php')) {
    $areas['CoreServiceProvider'] = ['schicht' => 'einstieg', 'kurz' => 'lädt alles automatisch', 'angebot' => [
        'titel' => 'Start',
        'gruppe' => 'hintergrund',
        'pflicht' => 'automatisch',
        'text' => 'Lädt den Core beim Start des Moduls.',
    ]];
    $paths['src/CoreServiceProvider.php'] = 'CoreServiceProvider';
}

/** Bereich einer Datei (relativ zu root) über den längsten passenden Pfad. */
$areaOf = function (string $relative) use ($paths): ?string {
    $best = null;
    $length = -1;
    foreach ($paths as $path => $name) {
        $match = str_ends_with($path, '/') ? str_starts_with($relative, $path) : $relative === $path;
        if ($match && strlen($path) > $length) {
            [$best, $length] = [$name, strlen($path)];
        }
    }

    return $best;
};

// Abhängigkeiten aus den Verweisen
$edges = [];
$unassigned = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $relative = substr($file->getPathname(), strlen($root) + 1);
    $from = $areaOf($relative);
    if ($from === null) {
        $unassigned[] = $relative;

        continue;
    }
    preg_match_all('/EduKSX\\\\Core\\\\([A-Za-z0-9_]+)/', (string) file_get_contents($file->getPathname()), $m);
    foreach (array_unique($m[1]) as $segment) {
        $target = is_dir($root.'/src/'.$segment) ? 'src/'.$segment.'/' : 'src/'.$segment.'.php';
        $to = $areaOf($target);
        if ($to !== null && $to !== $from) {
            $edges[$from][$to] = true;
        }
    }
}
ksort($edges);
foreach ($edges as &$targets) {
    ksort($targets);   // unabhängig von der Reihenfolge im Dateisystem
}
unset($targets);

// Verstösse: Verweis nach oben, Kreise
$violations = [];
$upward = [];
foreach ($edges as $from => $targets) {
    foreach (array_keys($targets) as $to) {
        if (SCHICHTEN[$areas[$to]['schicht']] > SCHICHTEN[$areas[$from]['schicht']]) {
            $violations[] = "{$from} → {$to}: verweist auf eine höhere Schicht ({$areas[$from]['schicht']} → {$areas[$to]['schicht']})";
            $upward[$from][$to] = true;
        }
    }
}
$cycles = [];
$state = [];
$stack = [];
$visit = function (string $node) use (&$visit, &$state, &$stack, &$cycles, $edges): void {
    $state[$node] = 1;
    $stack[] = $node;
    foreach (array_keys($edges[$node] ?? []) as $next) {
        if (($state[$next] ?? 0) === 1) {
            $cycle = array_slice($stack, (int) array_search($next, $stack, true));
            $cycle[] = $next;
            $cycles[] = $cycle;
        } elseif (($state[$next] ?? 0) === 0) {
            $visit($next);
        }
    }
    array_pop($stack);
    $state[$node] = 2;
};
foreach (array_keys($areas) as $node) {
    if (($state[$node] ?? 0) === 0) {
        $visit($node);
    }
}
$inCycle = [];
foreach ($cycles as $cycle) {
    $violations[] = 'Kreis: '.implode(' → ', $cycle);
    for ($i = 0; $i < count($cycle) - 1; $i++) {
        $inCycle[$cycle[$i]][$cycle[$i + 1]] = true;
    }
}
foreach ($unassigned as $file) {
    $violations[] = "{$file}: keinem Bereich mit Schicht zugeordnet (tests/bausteine.php)";
}

if ($command === 'check') {
    if ($violations === []) {
        echo 'Schichten eingehalten: '.count($areas).' Bereiche, '.array_sum(array_map('count', $edges))." Abhängigkeiten, keine Rückbezüge.\n";
        exit(0);
    }
    fwrite(STDERR, "Verstösse gegen die Schichten (tests/bausteine.php):\n- ".implode("\n- ", $violations)."\n");
    exit(1);
}

if ($command === 'json' || $command === 'update') {
    $list = [];
    foreach ($edges as $from => $targets) {
        foreach (array_keys($targets) as $to) {
            $list[] = ['von' => $from, 'nach' => $to, 'rueckbezug' => isset($upward[$from][$to]) || isset($inCycle[$from][$to])];
        }
    }
    $json = json_encode([
        'schichten' => array_keys(SCHICHTEN),
        'bereiche' => $areas,
        'abhaengigkeiten' => $list,
        'verstoesse' => $violations,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    if ($command === 'update') {
        file_put_contents($root.'/site/bereiche.json', $json);
        echo "site/bereiche.json geschrieben.\n";
    } else {
        echo $json;
    }
    exit(0);
}

fwrite(STDERR, "Aufruf: php bin/bereiche.php check|json|update [--root=…] [--matrix=…]\n");
exit(2);
