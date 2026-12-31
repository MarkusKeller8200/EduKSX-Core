<?php

namespace EduKSX\Core\Testing;

use Closure;
use InvalidArgumentException;

/**
 * Angaben eines Moduls für die Prüfung aller Routen (Architektur KONZEPT-API-GUIDELINE C10 Nr. 5, #631). Die Prüfung selbst
 * steht in {@see AssertsRouteMatrix}, die Liste der Routen kommt aus der Anwendung:
 *
 *     RouteMatrix::make(login: '/anmelden')
 *         ->actor('admin', fn () => $this->actingAs($this->admin()))
 *         ->actor('lesend', fn () => $this->actingAs($this->reader()))
 *         ->actor('andere Schule', fn () => $this->actingAs($this->foreignAdmin()))
 *         ->public('GET /', 'Startseite ohne Personendaten')
 *         ->guarded('GET /profil', 'lesend', because: 'jedes angemeldete Konto sieht nur sich selbst')
 *         ->guarded('DELETE /begriffe/{term}', 'admin', tooLow: 'lesend', foreign: 'andere Schule',
 *             parameters: fn () => ['term' => $this->term()->id]);
 *
 * Eine Route heisst «METHODE /pfad» wie in der Anwendung, mit Domain «METHODE domain/pfad», mehrere Methoden «GET|POST /pfad».
 * Platzhalter wie `/admin/*` gibt es nicht: Eine neue Route darf nie still unter eine bestehende Angabe fallen.
 *
 * @experimental
 */
final class RouteMatrix
{
    /** @var array<string, Closure(): mixed> */
    private array $actors = [];

    /** @var array<string, RouteMatrixEntry> */
    private array $entries = [];

    private function __construct(public readonly ?string $login) {}

    /** @param  string|null  $login  Pfad der Anmeldeseite: Nur eine Weiterleitung dorthin gilt als abgewiesen */
    public static function make(?string $login = null): self
    {
        return new self($login === null ? null : '/'.trim($login, '/'));
    }

    /**
     * Konto, mit dem die Prüfung Anfragen stellt. Läuft vor jeder Anfrage neu, nach dem Leeren von Anmeldung, Sitzung und
     * Kopfzeilen: anmelden und, wo nötig, den zweiten Faktor als frisch bestätigt setzen. Auch beim Konto mit zu tiefer Rolle,
     * sonst weist schon der fehlende Faktor ab und nicht das fehlende Recht.
     *
     * @param  Closure(): mixed  $sign
     */
    public function actor(string $name, Closure $sign): self
    {
        $this->actors[$name] = $sign;

        return $this;
    }

    /** Route ohne Anmeldung, jede einzeln und mit Begründung. */
    public function public(string $route, string $reason): self
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException("Öffentliche Route «{$route}»: Begründung fehlt (C10 Nr. 5).");
        }

        return $this->add($route, new RouteMatrixEntry(public: true));
    }

    /**
     * Route nur mit Anmeldung. Die Prüfung verlangt, dass sie ohne Anmeldung, mit zu tiefer Rolle und mit fremder Kennung
     * abweist und das zulässige Konto durchlässt.
     *
     * @param  string  $as  zulässiges Konto aus {@see actor()}
     * @param  string|list<string>  $tooLow  Konten derselben Organisation ohne das Recht
     * @param  string|list<string>  $foreign  Konten mit demselben Recht, denen der Datensatz nicht gehört: anderes Konto, andere Organisation. Ohne das Recht belegte die Abweisung nur dessen Fehlen
     * @param  string|null  $because  Begründung, wenn `tooLow` fehlt oder wenn `foreign` fehlt, obwohl die Route eine Kennung oder Eingaben annimmt
     * @param  Closure(): array<string, mixed>|null  $parameters  Werte der Platzhalter im Pfad; läuft einmal je Methode, darf also einen frischen Datensatz anlegen
     * @param  Closure(): array<string, mixed>|null  $data  Eingaben, nach `$parameters` gelesen
     * @param  Closure(): mixed|null  $unchanged  Stand der betroffenen Daten; nach jeder Abweisung muss er gleich sein. Nur damit
     *                                            gilt auch eine Weiterleitung mit Fehlermeldung als abgewiesen
     */
    public function guarded(string $route, string $as, string|array $tooLow = [], string|array $foreign = [], ?string $because = null,
        ?Closure $parameters = null, ?Closure $data = null, bool $json = false, ?Closure $unchanged = null): self
    {
        $reasoned = trim((string) $because) !== '';
        if (! $reasoned && (array) $tooLow === []) {
            throw new InvalidArgumentException("Route «{$route}»: Konto mit zu tiefer Rolle oder Begründung fehlt (C10 Nr. 5).");
        }
        if (! $reasoned && (array) $foreign === [] && ($data !== null || str_contains($route, '{'))) {
            throw new InvalidArgumentException("Route «{$route}»: Konto mit fremder Kennung oder Begründung fehlt (C10 Nr. 5).");
        }
        foreach ([$as, ...(array) $tooLow, ...(array) $foreign] as $name) {
            if (! isset($this->actors[$name])) {
                throw new InvalidArgumentException("Route «{$route}»: Konto «{$name}» ist nicht mit actor() angegeben.");
            }
        }

        return $this->add($route, new RouteMatrixEntry(false, $as, (array) $tooLow, (array) $foreign, $parameters, $data, $json, $unchanged));
    }

    /**
     * @internal
     *
     * @return array<string, RouteMatrixEntry> «METHODE /pfad» → Angabe
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @internal */
    public function sign(string $actor): void
    {
        ($this->actors[$actor])();
    }

    private function add(string $route, RouteMatrixEntry $entry): self
    {
        if (preg_match('#^([A-Z]+(?:\|[A-Z]+)*) ([^\s*]*/[^\s*]*)$#', $route, $match) !== 1) {
            throw new InvalidArgumentException("Route «{$route}»: erwartet «METHODE /pfad», ohne Platzhalter mit *.");
        }
        foreach (explode('|', $match[1]) as $method) {
            $key = $method.' '.$match[2];
            if (isset($this->entries[$key])) {
                throw new InvalidArgumentException("Route «{$key}» ist zweimal angegeben.");
            }
            $this->entries[$key] = $entry;
        }

        return $this;
    }
}
