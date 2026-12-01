# ADR-0011 — Cocher dans un planning, supprimer dans la structure

- **Status**: accepted — Date: 2026-12-01 — réalisé sur `lot/conception`. Précise la décision 2 et la décision 4 de
  l'[ADR-0008](adr-0008-planning-bubble.md) (la structure au-dessus des plannings ; l'alerte avant la suppression).

## Contexte

Une équipe ou un gymnase sert plusieurs plannings (celui de la saison, une période). Le gestionnaire a deux gestes qui se
ressemblent et qui n'ont pas la même portée : « cette équipe ne joue pas pendant les vacances de février » (un planning) et
« cette équipe n'existe plus au club » (tous les plannings, et ce qui en dépend). Sans frontière écrite, un geste de planning
finit par supprimer la structure, ou la suppression de la structure passe sans que rien n'ait été montré.

## Décision

1. **Cocher ou décocher se fait par planning, planning de saison compris, et ne touche que ce planning.** La case est une
   ligne par (planning, équipe) dans `plan_team` et par (planning, gymnase) dans `plan_venue`, colonne `participates`
   (`backend/src/Entity/PlanTeam.php:24`, `:65` ; `backend/src/Entity/PlanVenue.php:36-39`, `:70`) ; un `PUT` écrit cette ligne
   et aucune autre (`PlanTeamStateProcessor.php:19-21`, `PlanVenueStateProcessor.php:15-17`). La demande au moteur ne lit que
   les lignes cochées de son planning (`ScheduleConstraintBuilder.php:883` lit `PlanComposition::uncheckedOf`, `backend/src/Plans/PlanComposition.php:238`).
2. **Décocher une équipe retire ce qui lui est réservé dans ce planning, avec une annonce et un jeton.**
   `GET /api/plan_teams/{id}/uncheck-impact` (`PlanTeamUncheckImpactController.php:37`) dit ce qui part
   — ses créneaux réservés, sa part d'une réservation de groupe (les autres membres gardent la leur), ses séances verrouillées
   — et ce qui dort (ses règles, ses passerelles, ses groupes) (`TeamUncheck.php:41-49`). Dès qu'une ligne retire quelque chose,
   le `PUT participates:false` exige `?confirm=<jeton>`, sinon 409 `impact_to_confirm`, rien n'est écrit
   (`PlanTeamStateProcessor.php:84-86`). Le jeton engage les identifiants des réservations et des séances retirées, pas leur nombre
   (`TeamUncheck.php:108-120`) ; le retrait se fait dans la transaction de la case, sous les verrous du club
   (`PlanTeamStateProcessor.php:79`, `:87-91`). Décocher une équipe sans rien à retirer passe d'un clic.
3. **Décocher un gymnase ne retire rien et ne demande rien** : sa ligne passe à faux, ses créneaux et ses réservations
   restent en base et sortent de la demande (`PlanVenue.php:20-21` ; `PlanVenueStateProcessor` n'a ni annonce ni jeton).
4. **Supprimer une équipe, un gymnase ou un coach se fait dans la structure seulement, avec une annonce et un jeton.**
   Aucune suppression n'est refusée d'office : celle qui emporte quelque chose est « forte » et ne passe qu'avec le
   `confirmToken` de `GET /api/{teams|venues|coaches}/{id}/deletion-impact` (`DeletionImpactCounter.php:151`, `:162` ;
   `StructureDeletionGate::assertConfirmed`, `StructureDeletionGate.php:74-83`), sinon 409 `impact_to_confirm`
   (`DeletionImpactToConfirmListener.php:42`) ; la suppression tient les verrous de génération et de placement du club
   (`StructureDeletionGate::underClubLocks`, `:42`). Les trois processeurs la branchent (`TeamStateProcessor.php:62`, `:78` ;
   `VenueStateProcessor.php:90`, `:100` ; `CoachStateProcessor.php:55`, `:66`).
5. **Un planning ne supprime jamais la structure.** Les éditeurs de planning de période montent la liste des équipes sans
   corbeille (`canDelete={false}`, `frontend/src/features/wizard/steps/TeamsStep.tsx:370`, `PeriodVenueGrid.tsx:202`) ; dans le
   Wizard du planning de saison, la corbeille n'existe que tant que le club n'a rien généré (`TeamsStep.tsx:52`, `:148`) et
   un renvoi vers la structure la remplace ensuite (`TeamsStep.tsx:143`).

## Conséquences

- Une équipe décochée de février garde tout dans les autres plannings : décocher U17F de février ne touche ni le planning de
  saison ni Pâques (ADR-0008, décision 2).
- Deux annonces, deux jetons, deux portées : `uncheck-impact` pour un planning, `deletion-impact` pour le club. Un client
  qui n'a pas lu l'annonce (un script compris) ne retire ni ne supprime rien de fort.
