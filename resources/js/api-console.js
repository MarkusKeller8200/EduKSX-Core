/**
 * Sichere Einstellungen für Scalar und Swagger UI (EduKSX-Core #606; Architektur KONZEPT-ADMINSEITEN ADS14). Reines JavaScript ohne
 * Abhängigkeit; das Modul bzw. `@eduksx/ui` liefert die beiden Pakete vom eigenen Server aus:
 *
 *     import { scalarOptions, swaggerOptions } from '../../vendor/eduksx/core/resources/js/api-console.js';
 *     createApiReference('#api', scalarOptions(props.api));
 *     SwaggerUI({ dom_id: '#api', ...swaggerOptions(props.api) });
 *
 * - Ausprobieren sendet nie die laufende Sitzung mit (`credentials: 'omit'`), nur ein bewusst eingegebenes Token. Die Seite
 *   speichert es nicht. Mit Sitzung lädt sie nur die eigene API-Beschreibung (`spec_url`).
 * - Nur Aufrufe an den eigenen Server. Schreibende Aufrufe gehen nur, wenn der Server sie erlaubt (`api.write`, in der Produktion ab
 *   Werk aus).
 * - Telemetrie, Proxy, KI-Funktionen, fremde Schriften und Prüfdienst sind aus. Die Kopfzeilen der Seite erzwingen das zusätzlich.
 */

const READING = ['GET', 'HEAD', 'OPTIONS'];

/** `fetch` für die Konsole: ohne Sitzung, nur eigener Server, schreibend nur mit Erlaubnis. */
export function guardedFetch(api, send = (input, init) => globalThis.fetch(input, init), origin = globalThis.location?.origin) {
    return async (input, init = {}) => {
        const isRequest = typeof Request !== 'undefined' && input instanceof Request;
        const method = String(init.method ?? (isRequest ? input.method : 'GET')).toUpperCase();
        const url = new URL(isRequest ? input.url : String(input), origin);
        if (url.origin !== origin) throw new Error('Aufrufe gehen nur an den eigenen Server.');
        if (!READING.includes(method) && api.write !== true) throw new Error('Schreibende Aufrufe sind hier ausgeschaltet.');
        // Einzige Ausnahme: die eigene Beschreibung laden. Die vollständige Fassung verlangt die Anmeldung.
        const own = method === 'GET' && api.spec_url && url.href === new URL(api.spec_url, origin).href;
        const safe = { ...init, credentials: own ? 'same-origin' : 'omit', referrerPolicy: 'no-referrer' };
        return send(isRequest ? new Request(input, safe) : url.href, isRequest ? undefined : safe);
    };
}

export function scalarOptions(api) {
    return {
        url: api.spec_url,
        customFetch: guardedFetch(api),
        telemetry: false,
        proxyUrl: '',
        agent: { disabled: true },
        mcp: { disabled: true },
        withDefaultFonts: false,
        persistAuth: false,
        showToolbar: 'never',
        showDeveloperTools: 'never',
        hideClientButton: true,
    };
}

export function swaggerOptions(api) {
    const send = guardedFetch(api);
    return {
        url: api.spec_url,
        validatorUrl: null,
        queryConfigEnabled: false,
        persistAuthorization: false,
        withCredentials: false,
        supportedSubmitMethods: api.write === true ? ['get', 'head', 'options', 'put', 'post', 'patch', 'delete'] : ['get', 'head'],
        requestInterceptor: (request) => {
            request.credentials = request.loadSpec === true ? 'same-origin' : 'omit';
            request.userFetch = (url, options) => send(url, options ?? request);
            return request;
        },
    };
}
