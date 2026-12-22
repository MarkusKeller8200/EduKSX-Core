<?php

// Anmeldung (KONZEPT-ANMELDUNG §3): Texte bleiben generisch und verraten nicht, ob ein Konto existiert.

return [
    'domain_not_allowed' => 'Diese E-Mail-Domain ist nicht erlaubt. Erlaubt: :domains.',
    'password_blocked' => 'Dieses Passwort ist zu bekannt. Bitte ein anderes wählen.',
    'session_expired' => 'Die Sitzung ist abgelaufen. Bitte neu anmelden.',
    'step_up_required' => 'Bitte diese Aktion mit dem Code aus der Authenticator-App bestätigen und danach wiederholen.',
    'step_up_title' => 'Aktion bestätigen',
    'step_up_hint' => 'Code aus der Authenticator-App eingeben. Die Bestätigung gilt :minutes Minuten.',
    'step_up_code' => 'Code',
    'step_up_submit' => 'Bestätigen',
    'step_up_wrong_code' => 'Der Code stimmt nicht.',
    'step_up_locked' => 'Zu viele Versuche. Bitte in :seconds Sekunden nochmals.',
    'step_up_confirmed' => 'Bestätigt. Sie können die Aktion jetzt ausführen.',
    'federation_failed' => 'Die Anmeldung beim Anbieter hat nicht geklappt. Bitte nochmals versuchen oder anders anmelden.',
    'session_ended_by_provider' => 'Sie wurden beim Anmeldedienst abgemeldet. Bitte melden Sie sich neu an.',
    'federation_step_up_failed' => 'Die Bestätigung beim Anbieter hat nicht geklappt. Bitte mit dem eigenen zweiten Faktor bestätigen.',
    'federation_link_title' => 'Konto verknüpfen',
    'federation_link_hint' => 'Sie melden sich zum ersten Mal über diesen Anbieter an. Bestätigen Sie einmalig mit Ihrer bisherigen Anmeldung, welches Konto zu Ihnen gehört.',
    'federation_link_dormant' => 'Mit dem Verknüpfen ruhen die Rollen, die Sie in diesem Modul lokal haben. Danach gelten die Rollen aus Ihrer Anmeldung über EduKSX-Ident.',
    'federation_link_login' => 'Bisherige Anmeldung (E-Mail-Adresse oder Benutzername)',
    'federation_link_password' => 'Bisheriges Passwort',
    'federation_link_code' => 'Code aus der Authenticator-App',
    'federation_link_code_hint' => 'Nur nötig, wenn Ihr Konto Verwaltungsrechte hat.',
    'federation_link_submit' => 'Bestätigen und verknüpfen',
    'federation_link_failed' => 'Die Angaben passen nicht. Bitte prüfen und nochmals versuchen.',
    'passkey_failed' => 'Die Anmeldung mit dem Passkey hat nicht geklappt. Bitte nochmals versuchen oder anders anmelden.',
    'passkey_label_hint' => 'Kurze Bezeichnung des Geräts, z. B. «Laptop» (höchstens 40 Zeichen). Bitte keine Namen oder andere Personendaten.',
    'passkey_biometrics_hint' => 'Der Fingerabdruck oder das Gesicht wird nur auf Ihrem Gerät geprüft; die Anwendung erhält keine biometrischen Daten. Synchronisierte Passkeys liegen beim Anbieter Ihres Geräts (z. B. Apple, Google oder Microsoft).',
    'passkey_last_factor' => 'Der letzte Faktor lässt sich nicht entfernen. Richten Sie zuerst einen anderen ein.',
];
