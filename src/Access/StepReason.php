<?php

namespace EduKSX\Core\Access;

/**
 * Feste Gründe, warum ein Schritt der Rechteverwaltung nicht geht (GV3). Eine Umsetzung von {@see AssignmentDesk} nennt
 * nur Gründe aus dieser Liste, nie einen freien Text; die Seite übersetzt sie (`eduksx::access.reason_…`).
 *
 * @experimental
 */
enum StepReason: string
{
    /** Das Recht oder die Befugnis für diese Organisation und diesen Geltungsbereich fehlt. */
    case MissingRight = 'missing_right';
    /** Den Eintrag gibt es in dieser Organisation nicht; auch die Antwort für Einträge einer anderen Organisation. */
    case NotFound = 'not_found';
    /** Es geht um das eigene Konto. */
    case OwnAccount = 'own_account';
    /** Eine andere Person muss entscheiden als die, die beantragt hat oder vertreten wird. */
    case SecondPerson = 'second_person';
    /** Die letzte Admin-Person der Organisation bleibt. */
    case LastAdmin = 'last_admin';
    /** Jemand anderes hat den Eintrag inzwischen geändert (GV7): Liste neu laden. */
    case Changed = 'changed';
    /** Im jetzigen Zustand gibt es diesen Schritt nicht. */
    case NotPossible = 'not_possible';
    /** Eine frische Anmeldung ist nötig (GV6); den Weg nennt {@see StepRefused::$signIn}. */
    case SignInRequired = 'sign_in_required';
    /** Diese Rolle braucht ein Enddatum. */
    case ExpiryRequired = 'expiry_required';
    /** Diese Zuweisung braucht eine Grundlage, etwa Vertrag oder Auftrag. */
    case BasisRequired = 'basis_required';
    /** Rolle, Geltungsbereich oder Zeitraum sind nicht zulässig. */
    case InvalidInput = 'invalid_input';
    /** Die Rolle lässt sich hier zurzeit nicht vergeben. */
    case RoleUnavailable = 'role_unavailable';
    /** Die Person hat die Rolle im selben Zeitraum schon, oder ein Antrag dafür ist offen. */
    case AlreadyAssigned = 'already_assigned';
    /** Verträgt sich nicht mit den anderen Rollen des Kontos (Funktionstrennung). */
    case Combination = 'combination';
    /** Für dieses Konto gibt es keine Rollen, etwa bei Notfallkonten. */
    case AccountUnsuitable = 'account_unsuitable';
    /** Das Konto hat keinen zweiten Faktor, die Rolle verlangt ihn. */
    case SecondFactorMissing = 'second_factor_missing';
    /** Eine andere Stelle führt das Konto oder die Organisation, etwa EduKSX-Ident. */
    case ManagedElsewhere = 'managed_elsewhere';
    /** Vergaben ruhen vorübergehend. */
    case Paused = 'paused';
    case Other = 'other';
}
