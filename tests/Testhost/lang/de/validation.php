<?php

// Deutsche Prüfmeldungen nur für den Testhost (#108), damit die Test-UI wie ein Modul mit `lang/de` aussieht.
return [
    'required' => ':Attribute ist erforderlich.',
    'string' => ':Attribute muss Text sein.',
    'email' => ':Attribute muss eine gültige E-Mail-Adresse sein.',
    'uuid' => ':Attribute muss eine UUID sein.',
    'integer' => ':Attribute muss eine ganze Zahl sein.',
    'boolean' => ':Attribute muss wahr oder falsch sein.',
    'array' => ':Attribute muss eine Liste sein.',
    'regex' => ':Attribute hat ein ungültiges Format.',
    'in' => 'Die Auswahl für :attribute ist ungültig.',
    'between' => ['numeric' => ':Attribute muss zwischen :min und :max liegen.'],
    'max' => ['string' => ':Attribute darf höchstens :max Zeichen haben.', 'numeric' => ':Attribute darf höchstens :max sein.'],
    'attributes' => ['port' => 'Port', 'encryption' => 'Verschlüsselung', 'username' => 'Benutzername', 'password' => 'Passwort', 'to' => 'Empfänger', 'provider' => 'Anbieter', 'signature' => 'Signatur'],
];
