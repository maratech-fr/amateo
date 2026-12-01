<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * RGPD — actions tracées dans le journal d'audit append-only (accountability).
 * Liste FERMÉE et volontairement courte : événements d'auth, opérations
 * destructrices et exercices de droits — pas un log applicatif générique.
 */
enum AuditAction: string
{
    case AUTH_REGISTER = 'auth.register';
    case AUTH_LOGIN_FAILED = 'auth.login_failed';
    case ACCOUNT_ERASED = 'account.erased';
    case EXPORT_USER = 'export.user';
    case EXPORT_CLUB = 'export.club';
    case ENTITY_DELETED = 'entity.deleted';
    case SEASON_RESET = 'season.reset';
    case SEASON_PURGED = 'season.purged';
    case CLUB_PURGED = 'club.purged';
    // P4-320 — gestes de GRILLE et de VERROU du plan : accountability RGPD (art. 5.2) sur qui a
    // touché quoi, quand, SANS PII. `lock.changed` = pose/retrait d'un verrou (ou « Charger »,
    // agrégé en un seul événement à compteur) ; `grid.changed` = création/édition d'un créneau de
    // grille, réglage de la ligne d'un gymnase ou d'une équipe dans une période, ou geste « vider » /
    // « reprendre » la grille d'un gymnase de période. Une suppression reste `entity.deleted`.
    case LOCK_CHANGED = 'lock.changed';
    case GRID_CHANGED = 'grid.changed';
    // P2-4 — le raccourci démo du register : émission d'une session démo + remplacement
    // du club démo précédent. Tracé GLOBALEMENT (club_id null) pour rester lisible même
    // après la suppression des lignes club détruites (M-3).
    case DEMO_SHORTCUT = 'demo.shortcut';
    // Chantier Membre — la fermeture programmée d'un club sans gestionnaire est ANNULÉE (reprise,
    // invitation gestionnaire acceptée, gestionnaire revenu à l'échéance). Ids seulement.
    case CLUB_CLOSURE_CANCELLED = 'club.closure_cancelled';
    // Chantier Membre (PR 3) — un Membre demande à devenir gestionnaire : la demande, son
    // annulation, sa transmission à l'adresse officielle (14 jours sans réponse), la promotion et le
    // refus. Détails = ids + `source` (`manager`, `official_address`, `console`, `invitation`).
    case MEMBERSHIP_ROLE_REQUESTED = 'membership.role_requested';
    case MEMBERSHIP_ROLE_REQUEST_CANCELLED = 'membership.role_request_cancelled';
    case MEMBERSHIP_ROLE_REQUEST_ESCALATED = 'membership.role_request_escalated';
    case MEMBERSHIP_ROLE_GRANTED = 'membership.role_granted';
    case MEMBERSHIP_ROLE_REFUSED = 'membership.role_refused';
    // Lot conception 3 — l'effacement d'une personne (RGPD, art. 17) par la commande de support
    // `app:people:erase`. Détails = identifiant de la fiche, identifiants des rôles retirés, comptes.
    case PERSON_ERASED = 'person.erased';
    // Lot conception 6 — la tâche de nuit vide la saison quittée de ses contacts (téléphones, e-mails, adresses).
    // Détails = identifiant de la saison et comptes, jamais un nom ni une adresse.
    case SEASON_CONTACTS_CLEARED = 'season.contacts_cleared';
}
