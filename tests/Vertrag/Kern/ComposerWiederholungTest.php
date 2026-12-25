<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPUnit\Framework\TestCase;

/** Abhängigkeiten in der CI (#536): Nach HTTP 429 höchstens drei weitere Versuche, bei jedem anderen Fehler sofort Schluss. */
final class ComposerWiederholungTest extends TestCase
{
    private const GEDROSSELT = 'The "https://codeload.github.com/x" file could not be downloaded (HTTP/2 429 )';

    private string $ordner;

    protected function setUp(): void
    {
        $this->ordner = sys_get_temp_dir().'/composer-'.bin2hex(random_bytes(6));
        mkdir($this->ordner);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->ordner.'/*') ?: []);
        rmdir($this->ordner);
    }

    public function test_nach_einer_drosselung_gelingt_der_naechste_versuch(): void
    {
        [$code, $ausgabe, $aufrufe] = $this->lauf(fehler: 1, meldung: self::GEDROSSELT);

        $this->assertSame(0, $code);
        $this->assertSame(2, $aufrufe);
        $this->assertStringContainsString('neuer Versuch', $ausgabe);
    }

    public function test_nach_drei_weiteren_versuchen_ist_schluss(): void
    {
        [$code, , $aufrufe] = $this->lauf(fehler: 9, meldung: self::GEDROSSELT);

        $this->assertSame(100, $code);
        $this->assertSame(4, $aufrufe);
    }

    public function test_ein_anderer_fehler_bricht_sofort_ab(): void
    {
        [$code, , $aufrufe] = $this->lauf(fehler: 9, meldung: 'Your requirements could not be resolved (HTTP/2 404 )');

        $this->assertSame(100, $code);
        $this->assertSame(1, $aufrufe);
    }

    /**
     * Ruft das Skript mit einem nachgebauten Composer auf, der die ersten Male scheitert.
     *
     * @return array{int, string, int} Exit-Code, Ausgabe, Anzahl Aufrufe
     */
    private function lauf(int $fehler, string $meldung): array
    {
        file_put_contents($this->ordner.'/composer', <<<'SH'
            #!/usr/bin/env bash
            echo "$*" >> "$ORDNER/aufrufe"
            [ "$(wc -l < "$ORDNER/aufrufe")" -gt "$FEHLER" ] && exit 0
            echo "$MELDUNG" >&2
            exit 100
            SH);
        chmod($this->ordner.'/composer', 0o755);

        $prozess = proc_open(
            ['bash', dirname(__DIR__, 3).'/.github/actions/abhaengigkeiten/composer.sh', 'install', '--no-progress'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $rohre,
            null,
            [
                'PATH' => $this->ordner.':'.getenv('PATH'), 'ORDNER' => $this->ordner, 'FEHLER' => (string) $fehler,
                'MELDUNG' => $meldung, 'COMPOSER_PAUSEN' => '0 0 0',
            ],
        );
        $this->assertIsResource($prozess);
        $ausgabe = (string) stream_get_contents($rohre[1]);
        $code = proc_close($prozess);
        $aufrufe = file($this->ordner.'/aufrufe', FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertSame(['install --no-progress'], array_values(array_unique($aufrufe)));

        return [$code, $ausgabe, count($aufrufe)];
    }
}
