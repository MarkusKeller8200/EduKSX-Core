@if ($kind === 'due')
Diese Instanz ist an EduKSX-Ident angeschlossen. Lokale Plattformrollen gelten noch bis {{ $time }}. Danach ruhen sie, und die Verwaltung der Plattform geht nur noch mit Rollen aus EduKSX-Ident.

Betroffene Rollen: {{ $number }}

Bitte rechtzeitig in EduKSX-Ident zwei Personen die Betriebsrolle geben und danach auf die Anmeldung über EduKSX-Ident umschalten.
@else
Mit dem Anschluss an EduKSX-Ident ruhen lokale Plattformrollen. Sie wirken nicht mehr. Gelöscht wurde nichts.

Neu ruhende Rollen: {{ $number }}
Zeitpunkt: {{ $time }}
@endif

Instanz: {{ $instance }}
