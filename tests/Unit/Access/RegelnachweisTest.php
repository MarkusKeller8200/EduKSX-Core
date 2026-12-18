<?php

namespace EduKSX\Core\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;

/**
 * Nachweis «jede Regel hat einen Test» (docs/KONZEPT-ROLLEN.md R35, #148): gleicht die Regeln des Konzepts mit
 * tests/regeln-rollen.php und den Kommentaren der Tests ab.
 */
final class RegelnachweisTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> Regeln des Konzepts (Tabellen «Regeln»), z. B. R1 */
    private static function rules(): array
    {
        preg_match_all('/^\| (R\d+) \|/m', (string) file_get_contents(self::root().'/docs/KONZEPT-ROLLEN.md'), $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return array{umgesetzt: list<string>, regeln: array<string, string>} */
    private static function register(): array
    {
        return require self::root().'/tests/regeln-rollen.php';
    }

    /**
     * Regel → Tests, die sie im Kommentar direkt über der Testmethode nennen.
     *
     * @return array<string, list<string>>
     */
    private static function tested(): array
    {
        $tested = [];
        foreach (['Unit/Access', 'Feature/Access', 'Feature/Events'] as $directory) {
            foreach (glob(self::root()."/tests/{$directory}/*Test.php") ?: [] as $file) {
                preg_match_all('~/\*\*((?:(?!\*/).)*)\*/\s*public function (test_\w+)~s', (string) file_get_contents($file), $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    preg_match_all('/\bR\d+\b/', $match[1], $rules);
                    foreach (array_unique($rules[0]) as $rule) {
                        $tested[$rule][] = basename($file, '.php').'::'.$match[2];
                    }
                }
            }
        }

        return $tested;
    }

    /** R35: Jede Regel des Konzepts ist einer Etappe zugeordnet; das Register nennt keine Regel, die es nicht gibt. */
    public function test_every_rule_is_assigned_to_a_stage(): void
    {
        $rules = self::rules();
        $register = array_keys(self::register()['regeln']);

        $this->assertGreaterThanOrEqual(45, count($rules), 'Die Regeln des Konzepts wurden nicht gefunden.');
        $this->assertSame([], array_values(array_diff($rules, $register)), 'Regel ohne Etappe in tests/regeln-rollen.php');
        $this->assertSame([], array_values(array_diff($register, $rules)), 'Regel im Register, die das Konzept nicht kennt');
    }

    /** R35: Jede Regel einer umgesetzten Etappe hat mindestens einen Test, der sie nennt. */
    public function test_every_rule_of_a_finished_stage_has_a_test(): void
    {
        $register = self::register();
        $tested = self::tested();
        $missing = [];
        foreach ($register['regeln'] as $rule => $stage) {
            if (in_array($stage, $register['umgesetzt'], true) && ! isset($tested[$rule])) {
                $missing[] = "{$rule} (Etappe {$stage})";
            }
        }

        $this->assertSame([], $missing, 'Regeln ohne Test');
    }
}
