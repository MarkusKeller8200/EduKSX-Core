<?php

namespace EduKSX\Core\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Monolog-Prozessor: nimmt den Text von Ausnahmen aus der Meldung (#649). Laravel meldet eine Ausnahme mit ihrem Text als
 * Meldung; bei einem Datenbankfehler stehen darin die Werte der Abfrage. An seiner Stelle steht die Klasse. Ebenso in einer
 * eigenen Meldung und in Feldern, die diesen Text enthalten (`['exception' => $e, 'error' => $e->getMessage()]`); der Rest davon
 * bleibt. Fehlt die Ausnahme im Kontext, ist ihr Text nicht zu erkennen: Module geben immer die Ausnahme selbst mit. Eingebunden über {@see UseEduksxFormat}.
 *
 * @internal
 */
final class OmitExceptionText implements ProcessorInterface
{
    /** Kürzere Texte werden nur ersetzt, wenn sie die ganze Meldung sind. */
    private const MIN_LENGTH = 4;

    public function __invoke(LogRecord $record): LogRecord
    {
        $exceptions = self::in($record);

        return $record->with(message: self::clean($record->message, $exceptions), context: self::fields($record->context, $exceptions), extra: self::fields($record->extra, $exceptions));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  list<Throwable>  $exceptions
     * @return array<array-key, mixed>
     */
    private static function fields(array $fields, array $exceptions): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => self::clean($value, $exceptions),
            is_array($value) => self::fields($value, $exceptions),
            default => $value,
        }, $fields);
    }

    /** @param  list<Throwable>  $exceptions */
    private static function clean(string $value, array $exceptions): string
    {
        $value = self::withoutTrace($value);
        foreach ($exceptions as $exception) {
            $text = $exception->getMessage();
            if ($text !== '' && $value === $text) {
                $value = $exception::class;
            } elseif (strlen($text) >= self::MIN_LENGTH) {
                $value = str_replace($text, '['.$exception::class.']', $value);
            }
        }

        return $value;
    }

    /** @return list<Throwable> Ausnahmen im Kontext mit ihren vorangehenden */
    public static function in(LogRecord $record): array
    {
        $found = [];
        $context = $record->context;
        array_walk_recursive($context, function (mixed $value) use (&$found): void {
            for ($e = $value; $e instanceof Throwable; $e = $e->getPrevious()) {
                $found[] = $e;
            }
        });

        return $found;
    }

    /** `Log::error($e)`: PHP macht daraus Text, Stelle und Aufrufliste samt Werten. Es bleiben Klasse und Stelle. */
    private static function withoutTrace(string $message): string
    {
        if (str_starts_with($message, '#0 ') && str_contains($message, '{main}')) {
            return '[Aufrufliste]';   // getTraceAsString(): enthält Werte von Argumenten
        }
        $end = strpos($message, "\nStack trace:\n#0 ");
        if ($end === false) {
            return $message;
        }
        $class = preg_match('/^[A-Za-z_][\w\\\\]*/', $message, $m) === 1 ? $m[0] : 'Ausnahme';
        $at = preg_match('/ in (\S+:\d+)$/D', substr($message, 0, $end), $m) === 1 ? ' in '.$m[1] : '';

        return $class.$at;
    }
}
