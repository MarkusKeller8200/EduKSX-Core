@switch($outcome)
@case('requested')
Ein heikler Schritt ist auf dem Server beantragt. Er wirkt erst, wenn eine zweite Person ihn bestätigt.
@break
@case('executed')
Ein heikler Schritt wurde auf dem Server ausgeführt.
@break
@case('denied')
Ein heikler Schritt auf dem Server wurde abgewiesen. Es hat sich nichts geändert.
@break
@default
Ein heikler Schritt auf dem Server ist gescheitert. Bitte den Stand prüfen.
@endswitch

Befehl: {{ $command }}
Schritt: {{ $step }}
Instanz: {{ $instance }}
Zeitpunkt: {{ $time }}

War das nicht vorgesehen, prüfen Sie bitte sofort das Sicherheitsprotokoll.
