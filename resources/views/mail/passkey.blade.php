<x-mail::message>
@if ($kind === 'setup')
# Passkey einrichten

Für Ihr Konto bei {{ config('app.name') }} wurde das Einrichten eines Passkeys verlangt. Sie brauchen dazu Ihr Passwort und ein Gerät mit Bildschirmsperre oder einen Sicherheitsschlüssel.

<x-mail::button :url="$url">Passkey einrichten</x-mail::button>

Der Link gilt einmal und {{ $minutes }} Minuten. Haben Sie das nicht verlangt? Dann kennt jemand Ihr Passwort. Benutzen Sie den Link nicht und melden Sie sich sofort bei der Verwaltung.
@elseif ($kind === 'recovery')
# Neuen Passkey einrichten

Für Ihr Konto bei {{ config('app.name') }} wurde ein neuer Passkey verlangt. Sie brauchen dazu einen Ihrer Wiederherstellungscodes.

<x-mail::button :url="$url">Neuen Passkey einrichten</x-mail::button>

Der Link gilt einmal und {{ $minutes }} Minuten. Haben Sie das nicht verlangt? Dann ignorieren Sie diese Nachricht und geben Sie niemandem einen Code.
@elseif ($kind === 'added')
# Passkey eingerichtet

Für Ihr Konto bei {{ config('app.name') }} wurde ein Passkey eingerichtet. Alle Sitzungen sind beendet, frühere Wiederherstellungscodes gelten nicht mehr. Haben Sie ein Gerät verloren? Dann entfernen Sie dessen Passkey in Ihrem Konto.

Waren Sie das nicht? Dann melden Sie sich sofort bei der Verwaltung.
@elseif ($kind === 'exception')
# Befristete Ausnahme

Die Verwaltung von {{ config('app.name') }} hat für Ihr Konto eine Ausnahme von der Passkey-Pflicht erteilt. Sie gilt bis {{ $until }}. Bis dahin melden Sie sich mit Passwort und Einmalcode an.

Haben Sie das nicht verlangt? Dann melden Sie sich bei der Verwaltung.
@else
# Ausnahme erteilt

In {{ config('app.name') }} hat die Verwaltung für ein Konto eine Ausnahme von der Passkey-Pflicht erteilt. Wer gehandelt hat und welches Konto betroffen ist, steht im Sicherheitsprotokoll.

Vorgang: {{ $case }}
@endif
</x-mail::message>
