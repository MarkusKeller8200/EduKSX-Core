@if ($kind === 'locked')
Bei Ihrem Konto in {{ $module }} wurde mehrmals ein falsches Passwort eingegeben. Die Anmeldung mit Passwort ist deshalb {{ $minutes }} Minuten gesperrt. Danach geht sie von selbst wieder.
Mit einem Passkey können Sie sich weiterhin anmelden, wenn Sie einen eingerichtet haben.

Zeitpunkt: {{ $time }}

Waren Sie das selbst? Dann müssen Sie nichts tun.
Waren Sie es nicht? Dann ändern Sie nach der nächsten Anmeldung Ihr Passwort und melden Sie sich bei der Verwaltung.
@else
Ihr Konto in {{ $module }} wurde in einer neuen Umgebung angemeldet, zum Beispiel in einem neuen Browser.

Zeitpunkt: {{ $time }}

Waren Sie das selbst? Dann müssen Sie nichts tun. Die Mail kommt auch, wenn Sie Cookies gelöscht haben oder privat surfen.
Waren Sie es nicht? Dann ändern Sie sofort Ihr Passwort und melden Sie sich bei der Verwaltung.
@endif
