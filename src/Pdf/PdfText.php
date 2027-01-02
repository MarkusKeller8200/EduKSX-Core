<?php

namespace EduKSX\Core\Pdf;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Text eines PDF lesen (#650): Text und Lage der Wörter je Seite mit `pdftotext` (Paket poppler-utils) auf dem eigenen Server, mit festen
 * Grenzen für Dateigrösse, Seiten, Ausgabe, Zeit und Speicher (`eduksx.pdf`). Kein Dokument verlässt den Server, nichts davon steht im
 * Protokoll. Das Ergebnis ist vollständig oder es gibt keines.
 *
 *     try {
 *         $pdf = PdfText::read($request->file('dokument')->getRealPath());
 *     } catch (PdfUnreadable $e) {
 *         return back()->withErrors(['dokument' => $e->getMessage()]);   // fester Text
 *     }
 *     $pdf->isScan() ? … : $pdf->text();   // $pdf->pages[0]->lines(): Wörter mit Lage
 *
 * Das Programm läuft ohne die Umgebung der Anwendung (keine Zugangsdaten) und darf keine Dateien schreiben. Grosse Dateien gehören in
 * die Warteschlange. Texterkennung für Scans gibt es im Core nicht.
 *
 * @experimental
 */
final class PdfText
{
    /** @throws PdfUnreadable */
    public static function read(string $path): PdfDocument
    {
        $file = str_contains($path, '://') ? false : realpath($path);   // nur Dateien; absolut, darum nie eine Option
        $head = $file !== false && is_file($file) ? file_get_contents($file, length: 1024) : false;
        if ($file === false || $head === false || ! str_contains($head, '%PDF-')) {
            throw new PdfUnreadable(PdfUnreadable::NOT_PDF);
        }
        if (filesize($file) > self::limit('max_bytes', 52428800)) {
            throw new PdfUnreadable(PdfUnreadable::TOO_LARGE);
        }
        $pages = self::limit('max_pages', 500);

        return new PdfDocument(self::pages(self::run(['-enc', 'UTF-8', '-bbox-layout', '-l', (string) ($pages + 1), $file, '-']), $pages), self::limit('min_characters', 25));
    }

    /** Ist das Programm auf diesem Server installiert? */
    public static function available(): bool
    {
        try {
            $process = self::process(['-v'], 5);

            return $process->run() === 0;
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /** @param  list<string>  $arguments */
    private static function run(array $arguments): string
    {
        $max = self::limit('max_output_bytes', 20971520);
        $out = $error = '';
        try {
            $process = self::process($arguments, self::limit('seconds', 30));
            $process->start();
            foreach ($process->getIterator() as $type => $part) {
                if ($type === Process::ERR) {
                    $error = substr($error.$part, 0, 4096);   // nur für die Art des Fehlers, nie ins Protokoll

                    continue;
                }
                $out .= $part;
                if (strlen($out) > $max) {
                    $process->stop(0);

                    throw new PdfUnreadable(PdfUnreadable::TOO_MUCH_TEXT);
                }
            }
            $exit = $process->wait();
        } catch (ProcessTimedOutException) {
            throw new PdfUnreadable(PdfUnreadable::TIMEOUT);
        } catch (ProcessSignaledException $e) {   // Rechenzeit aufgebraucht oder abgestürzt
            throw new PdfUnreadable(in_array($e->getSignal(), [9, 24], true) ? PdfUnreadable::TIMEOUT : PdfUnreadable::DAMAGED);
        } catch (ExceptionInterface) {
            throw new PdfUnreadable(PdfUnreadable::MISSING);   // proc_open gesperrt
        }
        if ($exit !== 0) {
            throw new PdfUnreadable(match (true) {
                in_array($exit, [126, 127], true) => PdfUnreadable::MISSING,
                $exit === 3 || str_contains($error, 'Incorrect password') => PdfUnreadable::LOCKED,
                default => PdfUnreadable::DAMAGED,
            });
        }

        return $out;
    }

    /** @param  list<string>  $arguments */
    private static function process(array $arguments, int $seconds): Process
    {
        $binary = config('eduksx.pdf.pdftotext', 'pdftotext');
        // Grenzen des Betriebssystems: Speicher, Rechenzeit, keine Dateien schreiben; `env -i`: ohne die Umgebung der Anwendung
        $script = 'ulimit -v "$1"; ulimit -t "$2"; ulimit -f 0; ulimit -c 0; shift 2; exec env -i PATH="$PATH" LC_ALL=C.UTF-8 "$@"';

        return new Process(['/bin/sh', '-c', $script, 'sh', (string) (self::limit('memory_mb', 512) * 1024), (string) $seconds, is_string($binary) && $binary !== '' ? $binary : 'pdftotext', ...$arguments],
            sys_get_temp_dir(), null, null, $seconds);
    }

    /** @return non-empty-list<PdfPage> */
    private static function pages(string $output, int $max): array
    {
        $pages = [];
        foreach (array_slice(preg_split('/<page (?=width=")/', $output) ?: [], 1) as $number => $part) {
            if ($number >= $max) {
                throw new PdfUnreadable(PdfUnreadable::TOO_MANY_PAGES);
            }
            $pages[] = PdfPage::parse($number + 1, $part);
        }
        if ($pages === [] || ! str_contains(substr($output, -64), '</html>')) {
            throw new PdfUnreadable(PdfUnreadable::DAMAGED);   // abgebrochene Ausgabe: nie nur ein Teil des Textes
        }

        return $pages;
    }

    private static function limit(string $key, int $default): int
    {
        $value = config('eduksx.pdf.'.$key);

        return is_int($value) && $value > 0 ? $value : $default;
    }
}
