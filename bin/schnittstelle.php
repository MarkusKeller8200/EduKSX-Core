<?php

/**
 * Öffentliche Schnittstelle von Core (#164). Jede Klasse unter src/ trägt in ihrem Docblock genau eine Stufe:
 *
 *   - `@api`: stabil, bricht nur mit Ankündigung (erst `@deprecated`, Entfernen frühestens im Release danach)
 *   - `@experimental`: experimentell, darf sich in jedem Release ändern
 *   - `@internal`: intern, nicht für Module gedacht
 *
 *   php bin/schnittstelle.php check   Stufen prüfen und stabile Klassen mit dem letzten Release vergleichen;
 *                                     Exit 1 bei Verstössen, Exit 2 bei fehlender Grundlage
 *   php bin/schnittstelle.php liste   Klassen je Stufe ausgeben
 *
 * Verglichen wird mit dem letzten Release-Tag (`vX.Y.Z` ohne Vorabversion). Als Bruch gilt bei einer stabilen Klasse:
 * Klasse entfernt oder herabgestuft, öffentliches Mitglied (Methode, Konstante, Eigenschaft, Fall eines Enums) entfernt
 * oder mit geänderter Signatur, Art oder Elternklasse geändert, Interface oder Trait entfernt, neu `final`, `abstract`
 * oder `readonly`, neue Methode in einem Interface, neue abstrakte Methode. Signaturen werden als Text verglichen. Erlaubt ist das Entfernen von allem, was im letzten Release `@deprecated` trug, und jede Ausnahme aus
 * tests/schnittstelle-ausnahmen.php (mit Begründung; wird nach dem Release geleert).
 *
 * Optionen: --root=<Ordner mit src/> --basis=<Ordner mit src/ des letzten Release> --gegen=<Git-Referenz>
 * --ausnahmen=<Datei>. Ohne Git-Verzeichnis (z. B. im installierten Paket) entfällt der Vergleich.
 */
const STUFEN = ['api' => 'stabil', 'experimental' => 'experimentell', 'internal' => 'intern'];

$command = $argv[1] ?? '';
$options = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--(root|basis|gegen|ausnahmen)=(.+)$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
    }
}
$root = rtrim($options['root'] ?? dirname(__DIR__), '/');

/**
 * Stufen laut Docblock der Klasse; gültig ist genau ein Eintrag.
 *
 * @return list<string>
 */
function stufen(?string $doc): array
{
    if ($doc === null) {
        return [];
    }
    $found = [];
    foreach (STUFEN as $tag => $stufe) {
        if (preg_match('/^\s*\/?\*+\s*@'.$tag.'\b/m', $doc) === 1) {
            $found[] = $stufe;
        }
    }

    return $found;
}

function veraltet(?string $doc): bool
{
    return $doc !== null && preg_match('/^\s*\/?\*+\s*@deprecated\b/m', $doc) === 1;
}

/**
 * Tokens zu einem Text mit einheitlichen Abständen.
 *
 * @param  list<PhpToken>  $tokens
 */
function text(array $tokens): string
{
    $out = '';
    foreach ($tokens as $token) {
        $out .= $token->is(T_WHITESPACE) ? ' ' : $token->text;
    }
    $out = (string) preg_replace('/\s+/', ' ', $out);
    $out = (string) preg_replace('/\s*([(),:=|&?\[\]])\s*/', '$1', $out);

    return trim((string) preg_replace('/,\)/', ')', $out));
}

/**
 * Klassen einer Datei mit Stufe, Kopf und öffentlichen Mitgliedern.
 *
 * @return array<string, array{datei: string, stufen: list<string>, veraltet: bool, art: string, eltern: string, interfaces: list<string>, merkmale: list<string>, mitglieder: array<string, array{signatur: string, veraltet: bool}>}>
 */
function klassen(string $code, string $datei): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $t): bool => ! $t->is([T_COMMENT, T_OPEN_TAG, T_INLINE_HTML])
    ));
    $count = count($tokens);
    $namespace = '';
    $classes = [];
    $depth = 0;
    $doc = null;
    $current = null;      // Name der Klasse, in deren Rumpf wir stehen (Tiefe 1)
    $statement = [];      // Tokens der laufenden Anweisung im Klassenrumpf
    $statementDoc = null;
    $header = [];         // Tokens seit der letzten Anweisung auf Tiefe 0

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if ($token->is(T_ATTRIBUTE)) { // #[…] überspringen
            for ($open = 1, $i++; $i < $count && $open > 0; $i++) {
                $open += match ($tokens[$i]->text) {
                    '[', '#[' => 1, ']' => -1, default => 0
                };
            }
            $i--;

            continue;
        }

        if ($depth === 0) {
            if ($token->is(T_DOC_COMMENT)) {
                $doc = $token->text;

                continue;
            }
            if ($token->is(T_NAMESPACE)) {
                $name = [];
                for ($i++; $i < $count && ! in_array($tokens[$i]->text, [';', '{'], true); $i++) {
                    $name[] = $tokens[$i];
                }
                $namespace = text($name);
                $doc = null;

                continue;
            }
            if ($token->text === ';') {
                $header = [];
                $doc = null;

                continue;
            }
            if ($token->id === ord('{')) {
                $depth = 1;
                $current = null;
                $kindAt = null;
                foreach ($header as $j => $h) {
                    if ($h->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                        $kindAt = $j;
                        break;
                    }
                }
                if ($kindAt !== null) {
                    $rest = array_values(array_filter(array_slice($header, $kindAt + 1), fn (PhpToken $t): bool => ! $t->is(T_WHITESPACE)));
                    $short = $rest[0]->text ?? '';
                    $parents = '';
                    $interfaces = [];
                    $mode = '';
                    foreach (array_slice($rest, 1) as $t) {
                        if ($t->is(T_EXTENDS) || $t->is(T_IMPLEMENTS)) {
                            $mode = $t->is(T_EXTENDS) ? 'extends' : 'implements';
                        } elseif ($t->text === ':') {
                            $mode = 'typ';
                        } elseif ($t->text !== ',') {
                            if ($mode === 'implements') {
                                $interfaces[] = ltrim($t->text, '\\');
                            } elseif ($mode !== '') {
                                $parents .= ($parents === '' ? '' : ',').ltrim($t->text, '\\');
                            }
                        }
                    }
                    $flags = [];
                    foreach (array_slice($header, 0, $kindAt) as $h) {
                        if ($h->is([T_FINAL, T_ABSTRACT, T_READONLY])) {
                            $flags[] = $h->text;
                        }
                    }
                    $current = ltrim($namespace.'\\'.$short, '\\');
                    $classes[$current] = [
                        'datei' => $datei, 'stufen' => stufen($doc), 'veraltet' => veraltet($doc),
                        'art' => $header[$kindAt]->text, 'eltern' => $parents, 'interfaces' => $interfaces,
                        'merkmale' => $flags, 'mitglieder' => [],
                    ];
                }
                $header = [];
                $doc = null;
                $statement = [];
                $statementDoc = null;

                continue;
            }
            $header[] = $token;

            continue;
        }

        // im Klassenrumpf
        if ($depth === 1) {
            if ($token->is(T_DOC_COMMENT)) {
                if ($statement === []) {
                    $statementDoc = $token->text;
                }

                continue;
            }
            if ($token->id === ord('}')) {
                $depth = 0;
                $current = null;

                continue;
            }
            $ends = $token->id === ord(';') || $token->id === ord('{');
            if (! $ends) {
                if ($statement !== [] || ! $token->is(T_WHITESPACE)) {
                    $statement[] = $token;
                }

                continue;
            }
            if ($current !== null && $statement !== []) {
                foreach (mitglieder($statement) as $key => $signature) {
                    $classes[$current]['mitglieder'][$key] = ['signatur' => $signature, 'veraltet' => veraltet($statementDoc)];
                }
            }
            $statement = [];
            $statementDoc = null;
            if ($token->id === ord('{')) {
                for ($open = 1, $i++; $i < $count && $open > 0; $i++) { // Rumpf überspringen
                    $open += match (true) {
                        $tokens[$i]->id === ord('{'), $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
                        $tokens[$i]->id === ord('}') => -1,
                        default => 0,
                    };
                }
                $i--;
            }

            continue;
        }
    }

    return $classes;
}

/**
 * Öffentliche Mitglieder aus einer Anweisung im Klassenrumpf: Schlüssel => Signatur. Leer bei privat und geschützt.
 * `use Trait` zählt als Mitglied, weil mit dem Trait dessen Methoden wegfallen.
 *
 * @param  list<PhpToken>  $statement
 * @return array<string, string>
 */
function mitglieder(array $statement): array
{
    $function = null;
    $const = false;
    $case = false;
    $use = false;
    $level = 0;
    $names = [];       // Namen von Konstanten bzw. Eigenschaften auf oberster Ebene
    $previous = null;
    $firstValue = null;
    foreach ($statement as $j => $t) {
        if (in_array($t->text, ['(', '['], true)) {
            $level++;
        } elseif (in_array($t->text, [')', ']'], true)) {
            $level--;
        }
        if ($t->is(T_WHITESPACE) || $level > 0 || $function !== null) {
            continue;
        }
        if ($t->is([T_PRIVATE, T_PROTECTED])) {
            return [];
        }
        if ($t->is(T_FUNCTION)) {
            $function = $j;
        } elseif ($t->is(T_USE)) {
            $use = true;
        } elseif ($t->is(T_CONST)) {
            $const = true;
        } elseif ($t->is(T_CASE)) {
            $case = true;
        } elseif ($t->is(T_VARIABLE) && ! $const) {
            $names[] = $t->text;
        } elseif ($t->text === '=' && $const && $previous !== null && preg_match('/^[A-Za-z_]\w*$/', $previous->text) === 1) {
            $names[] = $previous->text;
        }
        if ($t->text === '=' && $firstValue === null) {
            $firstValue = $j;
        }
        $previous = $t;
    }

    if ($function !== null) {
        foreach (array_slice($statement, $function + 1) as $t) {
            if (preg_match('/^[A-Za-z_]\w*$/', $t->text) === 1) {
                return [$t->text.'()' => text($statement)];
            }
        }

        return [];
    }
    if ($use) {
        $members = [];
        foreach ($statement as $t) {
            if ($t->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $members['use '.ltrim($t->text, '\\')] = 'use';
            }
        }

        return $members;
    }
    // Wert hinter «=» gehört nicht zur Signatur
    $head = text($firstValue === null ? $statement : array_slice($statement, 0, $firstValue));
    if ($case) {
        return [$head => $head];
    }
    $members = [];
    foreach ($names as $n => $name) {
        $members[$name] = $n === 0 ? $head : ($const ? 'const ' : '').$name;
    }

    return $members;
}

/**
 * Alle Klassen unter <root>/src.
 *
 * @return array<string, array{datei: string, stufen: list<string>, veraltet: bool, art: string, eltern: string, interfaces: list<string>, merkmale: list<string>, mitglieder: array<string, array{signatur: string, veraltet: bool}>}>
 */
function lesen(string $root): array
{
    $classes = [];
    if (! is_dir($root.'/src')) {
        return $classes;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $classes += klassen((string) file_get_contents($file->getPathname()), $relative);
        }
    }
    ksort($classes);

    return $classes;
}

$now = lesen($root);

if ($command === 'liste') {
    foreach (STUFEN as $stufe) {
        $names = array_keys(array_filter($now, fn (array $c): bool => $c['stufen'] === [$stufe]));
        echo $stufe.' ('.count($names).")\n";
        foreach ($names as $name) {
            echo '  '.$name."\n";
        }
    }
    exit(0);
}

if ($command !== 'check') {
    fwrite(STDERR, "Aufruf: php bin/schnittstelle.php check|liste [--root=…] [--basis=…] [--gegen=…] [--ausnahmen=…]\n");
    exit(2);
}

$problems = [];
foreach ($now as $name => $class) {
    if (count($class['stufen']) !== 1) {
        $problems[] = $class['datei'].': '.$name.' braucht genau eine Stufe im Docblock der Klasse (@api, @experimental oder @internal)';
    }
}

// Grundlage: Ordner (Tests) oder Release-Tag aus Git
$basis = $options['basis'] ?? null;
$label = $basis;
$temp = null;
if ($basis === null) {
    if (! file_exists($root.'/.git')) {
        echo "Schnittstelle: kein Git-Verzeichnis, Vergleich mit dem letzten Release entfällt.\n";
    } else {
        $ref = $options['gegen'] ?? null;
        if ($ref !== null && preg_match('/^[A-Za-z0-9][\w.\/-]*$/', $ref) !== 1) {
            fwrite(STDERR, "Schnittstelle: ungültige Referenz bei --gegen.\n");
            exit(2);
        }
        if ($ref === null) {
            exec('git -C '.escapeshellarg($root).' tag --list '.escapeshellarg('v[0-9]*').' --sort=-v:refname 2>/dev/null', $tags);
            foreach ($tags as $tag) {
                if (preg_match('/^v\d+\.\d+\.\d+$/', $tag) === 1) {
                    $ref = $tag;
                    break;
                }
            }
        }
        if ($ref === null) {
            fwrite(STDERR, "Schnittstelle: kein Release-Tag gefunden. Tags holen (git fetch --tags) oder --gegen=<Referenz> angeben.\n");
            exit(2);
        }
        $temp = sys_get_temp_dir().'/schnittstelle-'.bin2hex(random_bytes(4));
        mkdir($temp, 0700, true);
        exec('git -C '.escapeshellarg($root).' archive '.escapeshellarg($ref).' src | tar -x -C '.escapeshellarg($temp).' 2>&1', $out, $status);
        if ($status !== 0 || ! is_dir($temp.'/src')) {
            exec('rm -rf '.escapeshellarg($temp));
            fwrite(STDERR, "Schnittstelle: Stand {$ref} lässt sich nicht lesen.\n");
            exit(2);
        }
        $basis = $temp;
        $label = $ref;
    }
}

$compared = 0;
if ($basis !== null) {
    $before = lesen(rtrim($basis, '/'));
    if ($temp !== null) {
        exec('rm -rf '.escapeshellarg($temp));
    }
    $exceptionsFile = $options['ausnahmen'] ?? $root.'/tests/schnittstelle-ausnahmen.php';
    /** @var array<string, string> $exceptions */
    $exceptions = is_file($exceptionsFile) ? require $exceptionsFile : [];
    $allowed = fn (string $key): bool => trim((string) ($exceptions[$key] ?? '')) !== '';

    foreach ($before as $name => $old) {
        $new = $now[$name] ?? null;
        $wasStable = $old['stufen'] === ['stabil'];
        if ($new === null) {
            if ($wasStable && ! $old['veraltet'] && ! $allowed($name)) {
                $problems[] = $name.': stabile Klasse entfernt (erst @deprecated, Entfernen im Release danach)';
            }

            continue;
        }
        $isStable = $new['stufen'] === ['stabil'];
        if ($wasStable && ! $isStable && ! $old['veraltet'] && ! $allowed($name)) {
            $problems[] = $name.': war stabil und ist herabgestuft';
        }
        if (! $isStable || $allowed($name)) {
            continue;
        }
        $compared++;
        if ($old['art'] !== $new['art'] || $old['eltern'] !== $new['eltern']) {
            $problems[] = $name.': Art oder Elternklasse geändert';
        }
        foreach (array_diff($old['interfaces'], $new['interfaces']) as $interface) {
            $problems[] = $name.': Interface '.$interface.' entfernt';
        }
        foreach (array_diff($new['merkmale'], $old['merkmale']) as $flag) {
            $problems[] = $name.': neu '.$flag;
        }
        foreach (array_diff_key($new['mitglieder'], $old['mitglieder']) as $key => $member) {
            $abstract = str_ends_with($key, '()') && ($new['art'] === 'interface' || preg_match('/\babstract\b/', $member['signatur']) === 1);
            if ($abstract && ! $allowed($name.'::'.$key)) {
                $problems[] = $name.'::'.$key.': neue Methode, die jede Implementierung ergänzen muss';
            }
        }
        foreach ($old['mitglieder'] as $key => $member) {
            if ($allowed($name.'::'.$key)) {
                continue;
            }
            $current = $new['mitglieder'][$key] ?? null;
            if ($current === null) {
                if (! $member['veraltet']) {
                    $problems[] = $name.'::'.$key.': entfernt (erst @deprecated, Entfernen im Release danach)';
                }
            } elseif ($current['signatur'] !== $member['signatur']) {
                $problems[] = $name.'::'.$key.": Signatur geändert\n    vorher:  ".$member['signatur']."\n    jetzt:   ".$current['signatur'];
            }
        }
    }
}

if ($problems !== []) {
    fwrite(STDERR, 'Schnittstelle: '.count($problems)." Verstösse\n- ".implode("\n- ", $problems)."\n");
    fwrite(STDERR, "Gewollte Brüche mit Begründung in tests/schnittstelle-ausnahmen.php eintragen (README «Öffentliche Schnittstelle»).\n");
    exit(1);
}

$counts = array_count_values(array_map(fn (array $c): string => $c['stufen'][0], $now));
echo 'Schnittstelle: '.count($now).' Klassen ('.($counts['stabil'] ?? 0).' stabil, '.($counts['experimentell'] ?? 0)
    .' experimentell, '.($counts['intern'] ?? 0).' intern)'
    .($basis !== null ? ', '.$compared.' stabile mit '.$label.' verglichen' : '')."\n";
