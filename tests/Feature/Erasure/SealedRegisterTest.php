<?php

namespace EduKSX\Core\Tests\Feature\Erasure;

use Carbon\CarbonImmutable;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Erasure\SealedRegister;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\File;

/** Gemeinsamer Bau der Register ausserhalb der Datenbank (B3, #442). */
final class SealedRegisterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/eduksx-register-'.bin2hex(random_bytes(4));
        config(['eduksx.probe' => ['key' => ErasureRegister::generateKey(), 'previous_keys' => []]]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function register(): SealedRegister
    {
        return new SealedRegister('Proberegister', 'probe/1', $this->root, 'eduksx.probe', 'PROBE_KEY', 'probe');
    }

    /** @return list<string> */
    private function ids(): array
    {
        $ids = [];
        foreach ($this->register()->read() as $entry) {
            $ids[] = (string) $entry['id'];
        }

        return $ids;
    }

    private function unavailable(callable $step): string
    {
        try {
            $step();
        } catch (ErasureRegisterUnavailable $e) {
            $this->assertStringNotContainsString($this->root, $e->getMessage());

            return $e->getMessage();
        }
        self::fail('Erwartet: nicht verfügbar.');
    }

    public function test_archive_starts_anew_and_can_be_undone(): void
    {
        $register = $this->register();
        $this->assertFalse($register->started());
        $this->assertNull($register->archive());
        $register->append(['id' => 'a']);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMonth());
        $register->append(['id' => 'b']);
        $position = $register->position();
        $this->assertSame(2, $register->count());

        $archive = (string) $register->archive();
        $this->assertFalse($register->started());
        $register->append(['id' => 'c']);
        $this->assertSame(['c'], $this->ids());

        $register->restore($archive);
        $this->assertSame(['a', 'b'], $this->ids());
        $this->assertSame($position, $register->position());
        $this->assertDirectoryDoesNotExist($archive);
        $this->assertCount(1, glob($this->root.'/alt-*') ?: []);   // das kurz begonnene bleibt erhalten
    }

    public function test_key_change_and_missing_key(): void
    {
        $register = $this->register();
        $register->append(['id' => 'a']);
        $old = config('eduksx.probe.key');
        config(['eduksx.probe' => ['key' => ErasureRegister::generateKey(), 'previous_keys' => [$old]]]);
        $register->append(['id' => 'b']);
        $this->assertSame(['a', 'b'], $this->ids());
        config(['eduksx.probe.previous_keys' => []]);
        $this->assertStringContainsString('Schlüssel einer Zeile fehlt', $this->unavailable(fn () => $this->ids()));
        config(['eduksx.probe.key' => 'zu kurz']);
        $this->assertFalse($register->enabled());
        foreach ([fn () => $register->append(['id' => 'c']), fn () => $register->initialize(), fn () => $register->header()] as $step) {
            $this->assertStringContainsString('PROBE_KEY', $this->unavailable($step));
        }
    }

    public function test_changed_or_damaged_content(): void
    {
        $register = $this->register();
        $register->append(['id' => 'a']);
        $register->append(['id' => 'b']);
        $file = (glob($this->root.'/register-*.jsonl') ?: [''])[0];
        $content = (string) file_get_contents($file);
        [$first, $second] = explode("\n", $content);

        File::put($file, $second."\n");   // Zeile entfernt
        $this->assertStringContainsString('Kette unterbrochen', $this->unavailable(fn () => $this->ids()));
        $row = json_decode($first, true);
        File::put($file, json_encode([...$row, 'b' => base64_encode(random_bytes(80))])."\n");
        $this->assertStringContainsString('nicht entschlüsseln', $this->unavailable(fn () => $this->ids()));
        File::put($file, "kaputt\n");
        $this->assertStringContainsString('unlesbare Zeile', $this->unavailable(fn () => $this->ids()));
        File::put($file, $content.'halb');
        $this->assertStringContainsString('unvollständigen Zeile', $this->unavailable(fn () => $register->append(['id' => 'c'])));

        File::put($file, $content);
        File::put($this->root.'/register-2999-01.jsonl', '');
        $this->assertStringContainsString('Zukunft', $this->unavailable(fn () => $register->append(['id' => 'c'])));
        File::delete($this->root.'/register-2999-01.jsonl');
        $this->assertSame(['a', 'b'], $this->ids());

        foreach (['kein json', '{"format":"anderes/1","since":"2026-12-01T00:00:00Z"}', '{"format":"probe/1","since":"nie"}'] as $header) {
            File::put($this->root.'/register.json', $header);
            $this->assertStringContainsString('Kopf ungültig', $this->unavailable(fn () => $register->header()));
        }
    }

    public function test_directory_cannot_be_created(): void
    {
        File::put($this->root, 'eine Datei');
        $this->assertStringContainsString('nicht beschreibbar', $this->unavailable(fn () => $this->register()->append(['id' => 'a'])));
        File::delete($this->root);
    }
}
