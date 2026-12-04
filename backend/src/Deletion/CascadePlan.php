<?php

declare(strict_types=1);

namespace App\Deletion;

use App\Entity\CoachPlayerMembership;
use App\Entity\CoachWish;
use App\Entity\CoachWishMutualization;
use App\Entity\Fixture;
use App\Entity\MatchConstraint;
use App\Entity\PlanTeam;
use App\Entity\PlanTeamLink;
use App\Entity\PlanVenue;
use App\Entity\Reservation;
use App\Entity\ScheduleDiagnostic;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\TeamMatchHabit;
use App\Entity\VenueMatchWindow;
use App\Entity\VenueOccupancy;
use App\Entity\VenueTrainingSlot;
use App\Entity\VenueTravelTime;
use App\Enum\ConstraintScope;
use App\Plans\PlanComposition;

/**
 * **La** liste de ce qu'emporte la suppression d'une équipe, d'un gymnase ou d'un coach.
 *
 * Maison unique (P3-16) : `EntityCascadeDeleter` l'EXÉCUTE, `DeletionImpactCounter` la
 * COMPTE. Ajouter une destruction sans son annonce est devenu impossible — c'est le même
 * objet qui porte les deux, et `DeletionImpactParityTest` le falsifie dans les deux sens.
 *
 * ⚠ **L'ORDRE des étapes est significatif** et reproduit celui de l'implémentation
 * historique : les enfants avant les parents, les bascules de période avant leurs
 * contraintes. Réordonner, c'est risquer l'orphelin.
 *
 * ⚠ Ces entités n'ont **aucune association ORM ni clé étrangère** — chaque lien est une
 * simple colonne guid, donc rien ne cascade tout seul. La liste ci-dessous EST la seule
 * intégrité référentielle du produit.
 */
final class CascadePlan
{
    /** @return list<CascadeStep> */
    public static function forTeam(): array
    {
        return [
            // ⚠ AVANT la purge des réservations de l'équipe : une case n'est « bloc-complète »
            // que tant que la réservation de l'équipe supprimée y figure encore (P2-51 PR-7). Ne
            // supprime que les réservations des AUTRES membres ; celle de l'équipe part ci-dessous.
            new SharedBlockReservationPruneStep(new ImpactLabel('team_shared_reservation', 'réservation d\'entraînement mutualisé', 'réservations d\'entraînement mutualisé')),
            new DeleteByFieldStep(Reservation::class, 'teamId', new ImpactLabel('team_reservation', 'créneau réservé', 'créneaux réservés')),
            new DeleteByFieldStep(TeamCoach::class, 'teamId', new ImpactLabel('team_coach', 'coach lié', 'coachs liés')),
            new DeleteByFieldStep(CoachPlayerMembership::class, 'teamId', new ImpactLabel('team_coach_player', 'coach-joueur lié', 'coach-joueurs liés')),
            // P1-4 PR C — habitudes + liens suivent leur équipe (liens des DEUX côtés : le
            // couple est normalisé, l'équipe peut occuper l'une ou l'autre colonne).
            new DeleteByFieldStep(TeamMatchHabit::class, 'teamId', new ImpactLabel('team_match_habit', 'habitude de match', 'habitudes de match')),
            // P4-272 ④ — les INTERDICTIONS de gymnase visant cette équipe (scope TEAM,
            // scopeTargetId = teamId ; les règles CLUB portent un scopeTargetId nul, jamais
            // touchées ici). Sans elle, l'interdiction pendrait sur une équipe morte.
            new DeleteByFieldStep(MatchConstraint::class, 'scopeTargetId', new ImpactLabel('team_forbidden_venue', 'interdiction de gymnase', 'interdictions de gymnase')),
            // Lot 11 : la case de chaque planning part avec sa passerelle, annoncée seule (jamais comptée).
            new DeleteByFieldStep(PlanTeamLink::class, 'teamAId', new ImpactLabel('team_link_case_a', 'case de passerelle', 'cases de passerelle'), countedWhen: '1 = 0'),
            new DeleteByFieldStep(PlanTeamLink::class, 'teamBId', new ImpactLabel('team_link_case_b', 'case de passerelle', 'cases de passerelle'), countedWhen: '1 = 0'),
            new DeleteByFieldStep(TeamLink::class, 'teamAId', new ImpactLabel('team_link_a', 'lien entre équipes', 'liens entre équipes')),
            new DeleteByFieldStep(TeamLink::class, 'teamBId', new ImpactLabel('team_link_b', 'lien entre équipes', 'liens entre équipes')),
            new DeleteByFieldStep(ScheduleSlotTemplate::class, 'teamId', new ImpactLabel('team_slot', 'séance placée dans vos plannings', 'séances placées dans vos plannings')),
            // Un diagnostic est un constat du solveur sur une génération passée : il ne
            // survit pas à son sujet, et l'annoncer n'aiderait personne à décider.
            new DeleteByFieldStep(ScheduleDiagnostic::class, 'teamId', null),
            // Module matchs. Depuis le lot 6 (PR 2), une équipe engagée arrive ici aussi, sa suppression confirmée : ses
            // matchs partent pour de bon, compétition comprise — leurs entrées « à corriger dans FBI » d'abord.
            new TeamFixtureCorrectionStep,
            new DeleteByFieldStep(Fixture::class, 'teamId', new ImpactLabel('team_fixture', 'match', 'matchs')),
            // Lot 7, PR 3b — l'engagement de l'équipe part après ses matchs (la clé du match vers l'engagement les
            // attend), puis la compétition vidée, sans engagement ni match.
            new TeamEngagementStep(new ImpactLabel('team_competition', 'engagement en compétition', 'engagements en compétition')),
            // Lot 4, PR 3a — les lignes de l'équipe dans chaque plan partent toutes, celle du socle comprise ; la fenêtre
            // n'annonce que ses réglages de période, les lignes qui diffèrent du socle.
            new DeleteByFieldStep(PlanTeam::class, 'teamId', new ImpactLabel('team_period_override', 'réglage de période', 'réglages de période'), countedWhen: PlanComposition::DIFFERS_FROM_SOCLE_DQL),
            // #10 — sans équipe, une doléance n'a plus de sens : elle part.
            new DeleteByFieldStep(CoachWish::class, 'teamId', new ImpactLabel('team_coach_wish', 'demande de coach', 'demandes de coach')),
            // #10 D2 — la demande de mutualisation DONT CETTE ÉQUIPE EST LE SUJET part avec elle.
            // Une équipe PARTENAIRE supprimée n'est PAS retirée des `partnerTeamIds` des autres
            // lignes (JSON sans intégrité référentielle, aucun effet solveur) : elle est ignorée
            // à l'affichage, qui résout les ids en noms depuis les équipes vivantes — choix le
            // plus simple et sûr (une étape de purge JSON n'existe pas dans ce plan scalaire).
            new DeleteByFieldStep(CoachWishMutualization::class, 'teamId', new ImpactLabel('team_coach_mutualization', 'demande de mutualisation', 'demandes de mutualisation')),
            new CoachWishCampaignTeamStep,
            new ScopedConstraintStep(ConstraintScope::TEAM, new ImpactLabel('team_constraint', 'contrainte visant cette équipe', 'contraintes visant cette équipe')),
            // P2-51 — le bloc de mutualisation (SEULE notion de mutualisation depuis PR-7) meurt
            // ENTIER quand une équipe membre part : toutes ses lignes membres + le bloc lui-même.
            new SharedTrainingBlockPruneStep(new ImpactLabel('team_shared_block', 'bloc de mutualisation', 'blocs de mutualisation')),
        ];
    }

    /** @return list<CascadeStep> */
    public static function forVenue(): array
    {
        return [
            new DeleteByFieldStep(VenueTrainingSlot::class, 'venueId', new ImpactLabel('venue_slot', 'créneau de disponibilité', 'créneaux de disponibilité')),
            new DeleteByFieldStep(VenueMatchWindow::class, 'venueId', new ImpactLabel('venue_match_window', 'fenêtre de match', 'fenêtres de match')),
            // Les occupations du gymnase (saison et périodes) partent avec lui.
            new DeleteByFieldStep(VenueOccupancy::class, 'venueId', new ImpactLabel('venue_occupancy', 'occupation', 'occupations')),
            // P4-272 ④ — les INTERDICTIONS de gymnase pointant CE gymnase (scope TEAM,
            // venueId = ce gymnase ; les règles CLUB portent un venueId nul, jamais
            // touchées ici). Sans elle, l'interdiction pendrait sur un gymnase mort.
            new DeleteByFieldStep(MatchConstraint::class, 'venueId', new ImpactLabel('venue_forbidden_team', 'interdiction de gymnase', 'interdictions de gymnase')),
            // Lot 4, PR 3b — les lignes du gymnase dans chaque plan partent toutes ; la fenêtre n'annonce que ses
            // réglages de période, les lignes de période qui diffèrent du défaut (la case du planning de saison n'en est pas un).
            new DeleteByFieldStep(PlanVenue::class, 'venueId', new ImpactLabel('venue_period_override', 'réglage de période', 'réglages de période'), countedWhen: PlanComposition::VENUE_PERIOD_SETTING_DQL),
            // Les temps de trajet du gymnase, dans sa saison, partent avec lui (couple rangé : le gymnase peut
            // tenir l'une ou l'autre colonne, comme une passerelle).
            new DeleteByFieldStep(VenueTravelTime::class, 'venueAId', new ImpactLabel('venue_travel_time_a', 'barème de trajet', 'barèmes de trajet')),
            new DeleteByFieldStep(VenueTravelTime::class, 'venueBId', new ImpactLabel('venue_travel_time_b', 'barème de trajet', 'barèmes de trajet')),
            new DeleteByFieldStep(Reservation::class, 'venueId', new ImpactLabel('venue_reservation', 'réservation d\'équipe', 'réservations d\'équipe')),
            new DeleteByFieldStep(ScheduleSlotTemplate::class, 'venueId', new ImpactLabel('venue_slot_template', 'séance placée dans vos plannings', 'séances placées dans vos plannings')),
            new DeleteByFieldStep(ScheduleDiagnostic::class, 'venueId', null),
            new ScopedConstraintStep(ConstraintScope::FACILITY, new ImpactLabel('venue_constraint', 'contrainte visant ce gymnase', 'contraintes visant ce gymnase')),
            // Les règles dont un réglage NOMME ce gymnase (« impose ce gymnase »…) partent avec lui,
            // leurs bascules de période avant elles : laissées, elles sortaient l'équipe du planning.
            new VenueConfigConstraintStep(new ImpactLabel('venue_config_constraint', 'contrainte qui nomme ce gymnase', 'contraintes qui nomment ce gymnase')),
            // Lot 6, PR 2 — la suppression d'un gymnase qui accueille des matchs est forte, jamais refusée : TOUS les
            // matchs qui le désignent (joués, saisis, importés non placés compris) redeviennent « à placer », aucun ne
            // disparaît ni ne garde la salle supprimée.
            new FixtureVenueLossStep(new ImpactLabel(FixtureVenueLossStep::KEY, 'match qui perdra sa salle', 'matchs qui perdront leur salle')),
        ];
    }

    /**
     * Le CRÉNEAU de disponibilité — ses ÉPINGLAGES, pas ses résultats.
     *
     * Une réservation et le verrou HARD qu'elle a matérialisé sont **les deux faces d'un même
     * épinglage** : en supprimer une sans l'autre est précisément le bug d'orphelin que cette
     * cascade existe pour fermer (le verrou serait ré-injecté à chaque génération, sur un
     * créneau qui n'existe plus). Jamais les placements SOFT/NONE que le solveur a choisis à
     * cet horaire : ce sont des RÉSULTATS, ils appartiennent à leur version.
     *
     * @return list<CascadeStep>
     */
    public static function forSlot(): array
    {
        return [
            new SlotPinStep(Reservation::class, hardOnly: false, label: new ImpactLabel('slot_reservation', 'réservation d\'équipe', 'réservations d\'équipe')),
            new SlotPinStep(ScheduleSlotTemplate::class, hardOnly: true, label: new ImpactLabel('slot_hard_lock', 'séance verrouillée', 'séances verrouillées')),
        ];
    }

    /** @return list<CascadeStep> */
    public static function forCoach(): array
    {
        return [
            new DeleteByFieldStep(TeamCoach::class, 'coachId', new ImpactLabel('coach_team', 'équipe coachée', 'équipes coachées')),
            new DeleteByFieldStep(CoachPlayerMembership::class, 'coachId', new ImpactLabel('coach_player', 'équipe où il joue', 'équipes où il joue')),
            new DeleteByFieldStep(ScheduleDiagnostic::class, 'coachId', null),
            // P4-272 ⑤ — les INDISPONIBILITÉS de ce coach (scope COACH, scopeTargetId = coachId ;
            // les règles CLUB/interdictions TEAM portent un autre scopeTargetId, jamais touchées
            // ici). Sans elle, l'indisponibilité pendrait sur un coach mort.
            new DeleteByFieldStep(MatchConstraint::class, 'scopeTargetId', new ImpactLabel('coach_unavailability', 'indisponibilité de match', 'indisponibilités de match')),
            new ScopedConstraintStep(ConstraintScope::COACH, new ImpactLabel('coach_constraint', 'contrainte visant ce coach', 'contraintes visant ce coach')),
            // Une séance placée survit sans son coach — le moteur laisse `coachId` vide de
            // toute façon, on le remet à NULL plutôt que de détruire la séance.
            new ClearFieldStep(ScheduleSlotTemplate::class, 'coachId', new ImpactLabel('coach_slot', 'séance qui perdra son coach', 'séances qui perdront leur coach')),
            // #10 — la doléance SURVIT au coach supprimé, dé-attribuée : son info d'équipe
            // reste utile au plan de vacances.
            new ClearFieldStep(CoachWish::class, 'coachId', new ImpactLabel('coach_wish', 'demande qui perdra son auteur', 'demandes qui perdront leur auteur')),
            new CoachWishStaffLineStep,
            // #10 D2 — la demande de mutualisation SURVIT au coach supprimé, dé-attribuée (parité).
            new ClearFieldStep(CoachWishMutualization::class, 'coachId', new ImpactLabel('coach_mutualization', 'mutualisation qui perdra son auteur', 'mutualisations qui perdront leur auteur')),
        ];
    }
}
