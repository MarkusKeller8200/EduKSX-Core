<?php

// Titel der gemeinsamen Fehlercodes (API-Standard A6): für Menschen und übersetzt; `code` bleibt englisch.

return [
    'bad_request' => 'Die Anfrage ist ungültig.',
    'unauthenticated' => 'Anmeldung erforderlich.',
    'forbidden' => 'Keine Berechtigung.',
    'not_found' => 'Nicht gefunden.',
    'method_not_allowed' => 'Methode nicht erlaubt.',
    'conflict' => 'Konflikt mit dem aktuellen Stand.',
    'precondition_failed' => 'Der Stand hat sich inzwischen geändert.',
    'payload_too_large' => 'Die Anfrage ist zu gross.',
    'unsupported_media_type' => 'Format nicht unterstützt.',
    'validation_failed' => 'Die Eingaben sind nicht gültig.',
    'precondition_required' => 'If-Match fehlt.',
    'too_many_requests' => 'Zu viele Anfragen.',
    'internal_error' => 'Interner Fehler.',
    'service_unavailable' => 'Dienst vorübergehend nicht verfügbar.',
    'invalid_cursor' => 'Ungültiger Cursor.',
    'invalid_signature' => 'Signatur ungültig.',
    'invalid_event' => 'Ereignis ungültig.',
    'unknown_source' => 'Absender nicht zugelassen.',
    'event_failed' => 'Ereignis nicht verarbeitet.',
    'step_up_required' => 'Bestätigung mit dem zweiten Faktor nötig.',
    'processing_restricted' => 'Die Bearbeitung dieses Datensatzes ist eingeschränkt.',
    'purpose_missing' => 'Bitte einen Zweck aus der Liste wählen.',
    'idempotency_key_missing' => 'Idempotency-Key fehlt.',
    'idempotency_key_invalid' => 'Idempotency-Key ist ungültig.',
    'idempotency_key_reused' => 'Idempotency-Key gehört zu einer anderen Anfrage.',
    'idempotency_key_in_use' => 'Die erste Anfrage läuft noch.',
    'idempotent_response_unavailable' => 'Die Antwort ist nicht mehr abrufbar.',
];
