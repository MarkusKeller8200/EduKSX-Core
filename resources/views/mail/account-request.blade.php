<x-mail::message>
@if ($kind === 'invitation')
# Einladung

Sie wurden zu {{ config('app.name') }} eingeladen. Mit dem folgenden Link legen Sie Ihr Konto an und wählen Ihr Passwort.

<x-mail::button :url="$url">Einladung annehmen</x-mail::button>

Der Link gilt einmal und {{ intdiv((int) $validHours, 24) }} Tage.

@if ($passkey)
Dabei richten Sie einen Passkey ein. Sie brauchen dafür ein Telefon oder einen Computer mit Bildschirmsperre, sonst einen Sicherheitsschlüssel.
@endif
@elseif ($kind === 'confirm')
# Adresse bestätigen

Für diese Adresse wurde bei {{ config('app.name') }} eine Registrierung angefragt. Bitte bestätigen Sie, dass die Adresse Ihnen gehört.

<x-mail::button :url="$url">Adresse bestätigen</x-mail::button>

Der Link gilt einmal und {{ (int) $validHours }} Stunden.
@elseif ($kind === 'activation')
# Konto aktivieren

Ihr Konto bei {{ config('app.name') }} kann jetzt aktiviert werden. Mit dem folgenden Link wählen Sie Ihr Passwort.

<x-mail::button :url="$url">Konto aktivieren</x-mail::button>

Der Link gilt einmal und {{ (int) $validHours }} Stunden.
@else
# Ihre Registrierung

Ihre Registrierung bei {{ config('app.name') }} wurde nicht freigegeben. Ihre Angaben sind gelöscht.
@endif

Nicht angefordert? Dann ignorieren Sie diese Nachricht; es entsteht kein Konto.
</x-mail::message>
