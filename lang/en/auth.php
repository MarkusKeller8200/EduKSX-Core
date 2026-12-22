<?php

// Anmeldung (KONZEPT-ANMELDUNG §3): Texte bleiben generisch und verraten nicht, ob ein Konto existiert.

return [
    'domain_not_allowed' => 'This e-mail domain is not allowed. Allowed: :domains.',
    'password_blocked' => 'This password is too common. Please choose another one.',
    'session_expired' => 'Your session has expired. Please sign in again.',
    'step_up_required' => 'Please confirm this action with the code from your authenticator app and then repeat it.',
    'step_up_title' => 'Confirm action',
    'step_up_hint' => 'Enter the code from your authenticator app. The confirmation is valid for :minutes minutes.',
    'step_up_code' => 'Code',
    'step_up_submit' => 'Confirm',
    'step_up_wrong_code' => 'The code is not correct.',
    'step_up_locked' => 'Too many attempts. Please try again in :seconds seconds.',
    'step_up_confirmed' => 'Confirmed. You can now carry out the action.',
    'federation_failed' => 'Signing in with the provider did not work. Please try again or sign in another way.',
    'session_ended_by_provider' => 'You have been signed out by the sign-in service. Please sign in again.',
    'federation_step_up_failed' => 'Confirming with the provider did not work. Please confirm with your own second factor.',
    'federation_link_title' => 'Link your account',
    'federation_link_hint' => 'You are signing in with this provider for the first time. Confirm once with your previous sign-in which account is yours.',
    'federation_link_dormant' => 'When you link your account, the roles you hold locally in this module become dormant. From then on, the roles from your EduKSX-Ident sign-in apply.',
    'federation_link_login' => 'Previous sign-in (email address or user name)',
    'federation_link_password' => 'Previous password',
    'federation_link_code' => 'Code from the authenticator app',
    'federation_link_code_hint' => 'Only needed if your account has administration rights.',
    'federation_link_submit' => 'Confirm and link',
    'federation_link_failed' => 'The details do not match. Please check and try again.',
    'passkey_failed' => 'Signing in with the passkey did not work. Please try again or sign in another way.',
    'passkey_label_hint' => 'Short name for the device, e.g. “Laptop” (at most 40 characters). Please no names or other personal data.',
    'passkey_biometrics_hint' => 'Your fingerprint or face is checked on your device only; the application receives no biometric data. Synced passkeys are stored by your device’s provider (e.g. Apple, Google or Microsoft).',
    'passkey_last_factor' => 'The last factor cannot be removed. Please set up another one first.',
];
