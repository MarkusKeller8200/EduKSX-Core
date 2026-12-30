<x-mail::message>
@if ($kind === 'reset')
# Zweiter Faktor zurückgesetzt

Die Verwaltung von {{ config('app.name') }} hat den zweiten Faktor Ihres Kontos zurückgesetzt. Alle Sitzungen sind beendet. Richten Sie mit dem folgenden Link einen neuen zweiten Faktor ein.

<x-mail::button :url="$url">Zweiten Faktor einrichten</x-mail::button>

@if ($code)
Der Link gilt einmal und {{ $minutes }} Minuten. Sie brauchen dazu den Code, den Ihnen die Verwaltung persönlich gibt.
@else
Der Link gilt einmal und {{ $minutes }} Minuten. Sie brauchen dazu Ihr Passwort.
@endif

Haben Sie das nicht verlangt? Dann benutzen Sie den Link nicht und melden Sie sich sofort bei der Verwaltung.
@elseif ($kind === 'locked')
# Konto gesperrt

Ihr Konto in {{ config('app.name') }} ist gesperrt. Alle Sitzungen sind beendet, und Sie können sich nicht mehr anmelden.

Haben Sie Fragen dazu? Dann melden Sie sich bei der Verwaltung.
@elseif ($kind === 'unlocked')
# Konto wieder offen

Ihr Konto in {{ config('app.name') }} ist nicht mehr gesperrt. Sie können sich wieder anmelden.

Kommt das unerwartet? Dann melden Sie sich sofort bei der Verwaltung.
@elseif ($kind === 'locked_notice' || $kind === 'unlocked_notice')
# {{ $kind === 'locked_notice' ? 'Ein geschütztes Konto wurde gesperrt' : 'Ein geschütztes Konto wurde entsperrt' }}

Wer in {{ config('app.name') }} gehandelt hat und welches Konto betroffen ist, steht im Sicherheitsprotokoll.
@else
# Zweiter Faktor eines Kontos zurückgesetzt

In {{ config('app.name') }} hat die Verwaltung den zweiten Faktor eines Kontos zurückgesetzt. Wer gehandelt hat und welches Konto betroffen ist, steht im Sicherheitsprotokoll.

Vorgang: {{ $case }}
@endif
</x-mail::message>
