<?php

// Anmeldung (KONZEPT-ANMELDUNG §3): Texte bleiben generisch und verraten nicht, ob ein Konto existiert.

return [
    'domain_not_allowed' => "Ce domaine d'e-mail n'est pas autorisé. Autorisés : :domains.",
    'password_blocked' => 'Ce mot de passe est trop courant. Veuillez en choisir un autre.',
    'session_expired' => 'Votre session a expiré. Veuillez vous reconnecter.',
    'step_up_required' => "Veuillez confirmer cette action avec le code de l'application d'authentification, puis la répéter.",
    'step_up_title' => "Confirmer l'action",
    'step_up_hint' => "Saisissez le code de l'application d'authentification. La confirmation est valable :minutes minutes.",
    'step_up_code' => 'Code',
    'step_up_submit' => 'Confirmer',
    'step_up_wrong_code' => "Le code n'est pas correct.",
    'step_up_locked' => 'Trop de tentatives. Veuillez réessayer dans :seconds secondes.',
    'step_up_confirmed' => "Confirmé. Vous pouvez maintenant effectuer l'action.",
    'federation_failed' => "La connexion auprès du fournisseur n'a pas abouti. Veuillez réessayer ou vous connecter autrement.",
    'federation_step_up_failed' => "La confirmation auprès du fournisseur n'a pas abouti. Veuillez confirmer avec votre propre second facteur.",
    'federation_link_title' => 'Lier le compte',
    'federation_link_hint' => 'Vous vous connectez pour la première fois avec ce fournisseur. Confirmez une seule fois avec votre identifiant habituel quel compte vous appartient.',
    'federation_link_login' => 'Identifiant habituel (adresse e-mail ou nom d\'utilisateur)',
    'federation_link_password' => 'Mot de passe habituel',
    'federation_link_code' => 'Code de l\'application d\'authentification',
    'federation_link_code_hint' => 'Nécessaire uniquement si votre compte a des droits d\'administration.',
    'federation_link_submit' => 'Confirmer et lier',
    'federation_link_failed' => 'Les indications ne correspondent pas. Veuillez vérifier et réessayer.',
];
