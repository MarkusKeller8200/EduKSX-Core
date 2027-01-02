<?php

namespace EduKSX\Core\Mcp;

use EduKSX\Core\Settings\Settings;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server;
use LogicException;
use ReflectionClass;
use Throwable;

/**
 * Grundgerüst für den MCP-Server eines Moduls (#651, API-Standard D5, KI-Werkzeuge KW10): Schalter, Begrenzung, Fehler und Kennzeichnung
 * fremder Texte kommen aus dem Core. Server, Werkzeuge, Texte und Lizenzangabe bleiben im Modul.
 *
 *     McpServer::route('mcp', GlossaryServer::class);                  // routes/ai.php; Werkzeuge erben von ReadTool
 *     McpServer::route('mcp', RegistryServer::class, token: true);     // nur mit Token eines Servicekontos oder Dienstes
 *
 * Voraussetzung: `laravel/mcp` ab 1.2 und `eduksx.mcp.available`. Eingeschaltet wird der Server mit der Einstellung `mcp.enabled`;
 * ausgeschaltet antwortet jede Adresse mit 404. Ohne Token sieht ein Assistent nur Werkzeuge ohne Scope. Anfragen stehen nirgends im
 * Protokoll, nur Zugriffe mit einem Scope (Dienst und Scope, nie die Eingabe). Resources und Prompts des Pakets prüft der Core nicht: nur
 * für feste, öffentliche Texte verwenden.
 *
 * @experimental
 */
final class McpServer
{
    public const SETTING = 'mcp.enabled';

    /** Hat das Modul einen MCP-Server? */
    public static function available(): bool
    {
        return config('eduksx.mcp.available') === true;
    }

    /** Ist er eingeschaltet? Im Zweifel nein. */
    public static function enabled(): bool
    {
        try {
            return self::available() && app(Settings::class)->bool(self::SETTING);
        } catch (Throwable) {
            return false;
        }
    }

    /** @internal für den ServiceProvider */
    public static function register(Settings $settings): void
    {
        $settings->define(self::SETTING, [
            'type' => 'bool', 'default' => false, 'group' => 'system', 'label' => 'Zugriff für KI-Assistenten (MCP)',
            'hint' => 'KI-Assistenten können Inhalte dieses Moduls abrufen. Was sie erhalten, verarbeitet der Anbieter des Assistenten.',
        ]);
    }

    /**
     * Adresse des Servers mit Schalter, Begrenzung und Anmeldung der Dienste.
     *
     * @param  class-string<Server>  $server
     */
    public static function route(string $path, string $server, bool $token = false): Route
    {
        if (! class_exists(Mcp::class)) {
            throw new LogicException('Ein MCP-Server braucht das Paket laravel/mcp ab 1.2.');
        }
        foreach ((array) ((new ReflectionClass($server))->getDefaultProperties()['tools'] ?? []) as $tool) {
            if (! is_string($tool) || ! is_subclass_of($tool, ReadTool::class)) {
                throw new LogicException('MCP-Server «'.class_basename($server).'»: Jedes Werkzeug erbt von ReadTool, sonst fehlen Datenklassen und Protokoll.');
            }
        }
        $route = null;
        // als Gruppe: Auch GET und DELETE, die das Paket dazu anlegt, sind ausgeschaltet nicht erreichbar
        Router::middleware('eduksx.mcp'.($token ? ':token' : ''))->group(function () use ($path, $server, &$route): void {
            $route = Mcp::web($path, $server);
        });

        return $route ?? throw new LogicException('Adresse des MCP-Servers nicht angelegt.');
    }
}
