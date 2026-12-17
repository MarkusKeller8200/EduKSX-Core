<?php

namespace EduKSX\Core\Tests\Unit\Werkzeuge;

use PHPUnit\Framework\TestCase;

/** bin/schnittstelle.php (#164): Stufe je Klasse, Brüche an stabilen Klassen gegenüber dem letzten Release. */
final class SchnittstelleScriptTest extends TestCase
{
    private string $dir;

    private const STABIL = <<<'PHP'
        namespace EduKSX\Core\Basis;

        /**
         * Beispiel.
         *
         * @api
         */
        final class A implements \Countable
        {
            public const string ART = 'a';

            public function __construct(public readonly string $name, private int $geheim = 0) {}

            public function count(): int { return 1; }

            /** @deprecated seit 0.9, ersetzt durch count() */
            public function anzahl(): int { return 1; }

            public static function von(string $name, ?int $stufe = null): self { return new self($name); }

            protected function hilfe(): void {}
        }
        PHP;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/schnittstelle-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/alt/src/Basis', 0777, true);
        mkdir($this->dir.'/neu/src/Basis', 0777, true);
        file_put_contents($this->dir.'/ausnahmen.php', '<?php return [];');
        $this->write('alt', 'A', self::STABIL);
        $this->write('neu', 'A', self::STABIL);
        $this->write('alt', 'B', "namespace EduKSX\\Core\\Basis;\n/** @experimental */\nclass B { public function x(): void {} }");
        $this->write('neu', 'B', "namespace EduKSX\\Core\\Basis;\n/** @experimental */\nclass B { public function y(int \$a): void {} }");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function write(string $stand, string $class, string $code): void
    {
        file_put_contents($this->dir.'/'.$stand.'/src/Basis/'.$class.'.php', "<?php\n".$code."\n");
    }

    private function neu(string $search, string $replace): void
    {
        $this->assertStringContainsString($search, self::STABIL);
        $this->write('neu', 'A', str_replace($search, $replace, self::STABIL));
    }

    /** @return array{0: int, 1: string} */
    private function check(): array
    {
        $script = dirname(__DIR__, 3).'/bin/schnittstelle.php';
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' check --root='.escapeshellarg($this->dir.'/neu')
            .' --basis='.escapeshellarg($this->dir.'/alt').' --ausnahmen='.escapeshellarg($this->dir.'/ausnahmen.php').' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function test_unveraendert_und_experimentell_geaendert_ist_in_ordnung(): void
    {
        [$status, $output] = $this->check();

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('2 Klassen (1 stabil, 1 experimentell, 0 intern), 1 stabile', $output);
    }

    public function test_neue_methode_und_neues_interface_sind_kein_bruch(): void
    {
        $this->neu('implements \Countable', 'implements \Countable, \Stringable');
        [$status, $output] = $this->check();
        $this->assertSame(0, $status, $output);

        $this->neu('protected function hilfe(): void {}', "protected function andere(): void {}\n    public function neu(): void {}");
        [$status, $output] = $this->check();
        $this->assertSame(0, $status, $output);
    }

    public function test_geaenderte_signatur_ist_ein_bruch(): void
    {
        $this->neu('?int $stufe = null): self', 'int $stufe): self');

        [$status, $output] = $this->check();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('EduKSX\Core\Basis\A::von(): Signatur geändert', $output);
    }

    public function test_entfernte_methode_konstante_und_eigenschaft_sind_brueche(): void
    {
        $this->neu('public function count(): int { return 1; }', '');
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('A::count(): entfernt', $output);

        $this->neu("public const string ART = 'a';", '');
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('A::ART: entfernt', $output);

        $this->neu('public readonly string $name', 'string $name');
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('A::__construct(): Signatur geändert', $output);
    }

    public function test_veraltetes_darf_entfallen(): void
    {
        $this->neu("/** @deprecated seit 0.9, ersetzt durch count() */\n    public function anzahl(): int { return 1; }", '');

        [$status, $output] = $this->check();

        $this->assertSame(0, $status, $output);
    }

    public function test_entfernte_und_herabgestufte_klasse_sowie_entferntes_interface(): void
    {
        unlink($this->dir.'/neu/src/Basis/A.php');
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('EduKSX\Core\Basis\A: stabile Klasse entfernt', $output);

        $this->neu('@api', '@internal');
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('war stabil und ist herabgestuft', $output);

        $this->neu(' implements \Countable', '');
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('Interface Countable entfernt', $output);
    }

    public function test_ausnahme_mit_begruendung_laesst_den_bruch_zu(): void
    {
        $this->neu('?int $stufe = null): self', 'int $stufe): self');
        file_put_contents($this->dir.'/ausnahmen.php', "<?php return ['EduKSX\\\\Core\\\\Basis\\\\A::von()' => 'Stufe ist Pflicht (#1)'];");

        [$status, $output] = $this->check();

        $this->assertSame(0, $status, $output);
    }

    public function test_klasse_ohne_stufe_oder_mit_zwei_stufen_wird_gemeldet(): void
    {
        $this->write('neu', 'C', "namespace EduKSX\\Core\\Basis;\nclass C {}");
        $this->write('neu', 'D', "namespace EduKSX\\Core\\Basis;\n/**\n * @api\n * @internal\n */\nclass D {}");

        [$status, $output] = $this->check();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('EduKSX\Core\Basis\C braucht genau eine Stufe', $output);
        $this->assertStringContainsString('EduKSX\Core\Basis\D braucht genau eine Stufe', $output);
    }

    public function test_interface_trait_und_mehrere_konstanten(): void
    {
        $alt = "namespace EduKSX\\Core\\Basis;\n/** @api */\ninterface I { public const A = 1, B = 2; public function eins(): void; }";
        $this->write('alt', 'I', $alt);
        $this->write('neu', 'I', str_replace(', B = 2', '', $alt));
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('I::B: entfernt', $output);

        $this->write('neu', 'I', str_replace('eins(): void;', 'eins(): void; public function zwei(): void;', $alt));
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('I::zwei(): neue Methode, die jede Implementierung ergänzen muss', $output);

        $this->write('neu', 'I', $alt);
        $this->neu('public const string ART', "use \\EduKSX\\Core\\Basis\\T;\n    public const string ART");
        $this->write('alt', 'A', str_replace('public const string ART', "use T;\n    public const string ART", self::STABIL));
        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('A::use T: entfernt', $output);
    }

    public function test_klammer_in_zeichenkette_verschiebt_die_tiefe_nicht(): void
    {
        $alt = "namespace EduKSX\\Core\\Basis;\n/** @api */\nclass S { public function a(string \$x): string { return \"}\$x{\"; } public function b(): void {} }";
        $this->write('alt', 'S', $alt);
        $this->write('neu', 'S', str_replace(' public function b(): void {}', '', $alt));

        [$status, $output] = $this->check();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('S::b(): entfernt', $output);
    }

    public function test_neu_final_ist_ein_bruch(): void
    {
        $alt = "namespace EduKSX\\Core\\Basis;\n/** @api */\nclass F { public string \$feld = 'x'; }";
        $this->write('alt', 'F', $alt);
        $this->write('neu', 'F', str_replace('class F', 'final class F', $alt));

        [$status, $output] = $this->check();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('F: neu final', $output);
    }

    public function test_core_selbst_besteht_die_pruefung_der_stufen(): void
    {
        $script = dirname(__DIR__, 3).'/bin/schnittstelle.php';
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' liste 2>&1', $output, $status);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('EduKSX\Core\Security\SecurityLog', implode("\n", $output));
    }
}
