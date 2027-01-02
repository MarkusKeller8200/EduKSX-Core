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

Die Verwaltung von {{ config('app.name') }} hat für Ihr Konto eine Ausnahme von der Passkey-Pflicht erteilt. Sie gilt bis {{ $until }}. Bis dahin melden Sie sich mit dem Passwort an, und mit dem Einmalcode, wenn Sie einen haben.

Haben Sie das nicht verlangt? Dann melden Sie sich bei der Verwaltung.
@elseif ($kind === 'student_report')
# Passkeys der Lernenden

Lehrpersonen haben in {{ config('app.name') }} Passkeys von Lernenden bestätigt (Stand {{ $summary['until'] }}):

- erste Einrichtung: {{ $summary['first'] }}
- zurückgesetzt: {{ $summary['reset'] }}, durch {{ $summary['teachers'] }} {{ $summary['teachers'] === 1 ? 'Lehrperson' : 'Lehrpersonen' }}, höchstens {{ $summary['most'] }} je Lehrperson

Wer gehandelt hat und welche Konten betroffen sind, steht im Sicherheitsprotokoll. Diese Nachricht dient nur der Kontrolle, nie der Beurteilung von Lernenden oder Lehrpersonen.
@if ($summary['cases'] !== [])

Vorgänge: {{ implode(', ', $summary['cases']) }}
@endif
@elseif ($kind === 'student_password_report')
# Passwörter der Lernenden

Lehrpersonen haben in {{ config('app.name') }} das Zurücksetzen von Passwörtern freigegeben (Stand {{ $summary['until'] }}):

- freigegeben: {{ $summary['reset'] }}, durch {{ $summary['teachers'] }} {{ $summary['teachers'] === 1 ? 'Lehrperson' : 'Lehrpersonen' }}, höchstens {{ $summary['most'] }} je Lehrperson

Wer gehandelt hat und welche Konten betroffen sind, steht im Sicherheitsprotokoll. Diese Nachricht dient nur der Kontrolle, nie der Beurteilung von Lernenden oder Lehrpersonen.

Vorgänge: {{ implode(', ', $summary['cases']) }}
@else
# Ausnahme erteilt

In {{ config('app.name') }} hat die Verwaltung für ein Konto eine Ausnahme von der Passkey-Pflicht erteilt. Wer gehandelt hat und welches Konto betroffen ist, steht im Sicherheitsprotokoll.

Vorgang: {{ $case }}
@endif
</x-mail::message>
