@switch($event)
@case('created')
{{ $account }} wurde angelegt.
@break
@case('reset')
{{ $account }} hat neue Zugangsdaten. Die bisherigen gelten nicht mehr.
@break
@case('locked')
{{ $account }} wurde gesperrt.
@break
@case('removed')
{{ $account }} wurde entfernt.
@break
@case('code_failed')
{{ $account }}: Das Passwort war richtig, der zweite Faktor aber falsch.
@break
@default
{{ $account }} hat sich angemeldet.
@endswitch

Instanz: {{ $instance }}
Zeitpunkt: {{ $time }}

War das nicht vorgesehen, prüfen Sie bitte sofort das Sicherheitsprotokoll und lassen Sie das Konto auf dem Server sperren.
