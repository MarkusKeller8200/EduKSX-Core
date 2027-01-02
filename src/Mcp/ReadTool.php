<?php

namespace EduKSX\Core\Mcp;

use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Module;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Service\ServiceAccountToken;
use EduKSX\Core\Service\ServiceCaller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use LogicException;
use Throwable;

/**
 * Lesendes Werkzeug eines MCP-Servers (#651, API-Standard D5 und C4, KI-Werkzeuge KW10). Das Modul ruft in {@see read()} denselben
 * Service auf wie seine API und wirft dieselben Fehler; der Core macht daraus eine Antwort für den Assistenten.
 *
 *     final class ListTerms extends ReadTool
 *     {
 *         protected string $name = 'glossary_list_terms';
 *
 *         public function dataClasses(): array { return [DataClass::Public]; }
 *
 *         protected function read(Request $request): array { return app(Terms::class)->list($request->get('q')); }
 *     }
 *
 * - Der Name beginnt mit dem Modulschlüssel; Annotationen sind fest: nur lesen, keine fremden Systeme.
 * - Datenklassen wie die Operation der API. Personendaten nur mit Scope und nur, wenn das Werkzeug unter `eduksx.mcp.personal_tools`
 *   steht; besonders schützenswerte Daten und Geheimnisse nie.
 * - Mit {@see scope()} erscheint das Werkzeug nur Servicekonten und Diensten mit diesem Scope; jeder Zugriff steht im Protokoll der
 *   Servicekonten. Die Organisation steht unter {@see caller()}.
 * - Fremde Texte kennzeichnet {@see UntrustedContent::mark()}.
 *
 * @experimental
 */
abstract class ReadTool extends Tool
{
    /**
     * Datenklassen der Antwort (API-Standard C4).
     *
     * @return list<DataClass> mindestens eine
     */
    abstract public function dataClasses(): array;

    /**
     * Daten über den Service der API lesen. Eine Liste erscheint unter `items`.
     *
     * @return array<array-key, mixed>
     */
    abstract protected function read(Request $request): array;

    /** Scope, den ein Servicekonto oder Dienst braucht; null = für alle sichtbar. */
    public function scope(): ?string
    {
        return null;
    }

    /** Servicekonto oder Dienst dieser Anfrage; null ohne Token. */
    final protected function caller(): ?ServiceCaller
    {
        $caller = request()->attributes->get(ServiceCaller::ATTRIBUTE);

        return $caller instanceof ServiceCaller ? $caller : null;
    }

    /** Sichtbar und aufrufbar nur, was erlaubt ist; ein falsch gebautes Werkzeug ist ein Fehler. */
    final public function shouldRegister(): bool
    {
        $name = $this->name();
        $classes = $this->dataClasses();
        $scope = $this->scope();
        if (preg_match('/^'.preg_quote(Module::key(), '/').'_[a-z0-9_]{1,60}$/D', $name) !== 1) {
            throw new LogicException("MCP-Werkzeug «{$name}»: Der Name beginnt mit dem Modulschlüssel, z. B. ".Module::key().'_list_terms.');
        }
        if ($classes === [] || array_intersect(array_column($classes, 'value'), [DataClass::Sensitive->value, DataClass::Secret->value]) !== [] || ($scope !== null && ServiceAccessLog::isSensitive($scope))) {
            throw new LogicException("MCP-Werkzeug «{$name}»: Datenklassen fehlen oder sind über MCP nie erlaubt (API C4).");
        }
        if (in_array(DataClass::Personal, $classes, true) && ! in_array($name, (array) config('eduksx.mcp.personal_tools', []), true)) {
            return false;
        }
        if ($scope === null && in_array(DataClass::Personal, $classes, true)) {
            throw new LogicException("MCP-Werkzeug «{$name}»: Personendaten nur mit Scope, sonst wären sie ohne Anmeldung und ohne Protokoll abrufbar.");
        }

        return $scope === null || $this->caller()?->hasScope($scope) === true;
    }

    /** @return array<string, bool> */
    final public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        try {
            $scope = $this->scope();
            $caller = $this->caller();
            if ($scope !== null) {
                if ($caller === null || ! $caller->hasScope($scope)) {
                    return self::error('forbidden', 'Für dieses Werkzeug fehlt der Scope.');
                }
                $token = request()->attributes->get('service_token');
                ServiceAccessLog::record(request(), $caller, $scope, $token instanceof ServiceAccountToken ? $token : null);   // vor der Antwort: ohne Eintrag kein Zugriff
            }
            $data = $this->read($request);

            return Response::structured(array_is_list($data) ? ['items' => $data] : $data);
        } catch (ProblemException $e) {
            return self::error($e->problemCode, $e->getMessage(), $e->errors);
        } catch (ValidationException $e) {
            return self::error('validation_failed', 'Die Anfrage enthält ungültige Werte.', $e->errors());
        } catch (AuthorizationException) {
            return self::error('forbidden', 'Keine Berechtigung.');
        } catch (ModelNotFoundException) {
            return self::error('not_found', 'Nicht gefunden.');
        } catch (Throwable $e) {
            report($e);

            return self::error('internal_error', 'Interner Fehler.');   // nie der Text der Ausnahme
        }
    }

    /** @param  array<string, list<string>>  $errors */
    private static function error(string $code, string $detail, array $errors = []): Response
    {
        return Response::error((string) json_encode(array_filter(['code' => $code, 'detail' => $detail, 'errors' => $errors]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
