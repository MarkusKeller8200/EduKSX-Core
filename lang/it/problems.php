<?php

// Titel der gemeinsamen Fehlercodes (API-Standard A6): für Menschen und übersetzt; `code` bleibt englisch.

return [
    'bad_request' => 'La richiesta non è valida.',
    'unauthenticated' => 'Accesso richiesto.',
    'forbidden' => 'Accesso negato.',
    'not_found' => 'Non trovato.',
    'method_not_allowed' => 'Metodo non consentito.',
    'conflict' => 'Conflitto con lo stato attuale.',
    'precondition_failed' => 'Lo stato è cambiato nel frattempo.',
    'payload_too_large' => 'La richiesta è troppo grande.',
    'unsupported_media_type' => 'Formato non supportato.',
    'validation_failed' => 'I dati inseriti non sono validi.',
    'precondition_required' => 'Manca If-Match.',
    'too_many_requests' => 'Troppe richieste.',
    'internal_error' => 'Errore interno.',
    'service_unavailable' => 'Servizio temporaneamente non disponibile.',
    'invalid_cursor' => 'Cursore non valido.',
    'invalid_signature' => 'Firma non valida.',
    'invalid_event' => 'Evento non valido.',
    'unknown_source' => 'Mittente non autorizzato.',
    'event_failed' => 'Evento non elaborato.',
    'step_up_required' => 'Conferma con il secondo fattore necessaria.',
    'processing_restricted' => 'Il trattamento di questo record è limitato.',
    'purpose_missing' => 'Scegliere uno scopo dall’elenco.',
    'idempotency_key_missing' => 'Idempotency-Key mancante.',
    'idempotency_key_invalid' => 'Idempotency-Key non valido.',
    'idempotency_key_reused' => 'Idempotency-Key appartiene a un’altra richiesta.',
    'idempotency_key_in_use' => 'La prima richiesta è ancora in corso.',
    'idempotent_response_unavailable' => 'La risposta non è più disponibile.',
];
