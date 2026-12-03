# ADR-0008 — Chaque planning vit dans sa bulle ; la structure informe, elle ne supprime pas

- **Status**: accepted — Date: 2026-11-28 — réalisation livrée sur `lot/conception` (voir « État de la réalisation »).
  **Remplace** les décisions 6 et 10 de l'[ADR-0007](adr-0007-cold-socle-in-force.md),
  l'invariant 14 de l'[ADR-0002](adr-0002-pattern-plan.md) et le point « revalider une autre version de saison détruit
  les plans de période non commencés » de l'[ADR-0004](adr-0004-period-plan-birth-as-socle-copy.md).
- Décision du fondateur, 2026-11-28. Cible produit : [`specs/evolution/conception-cible.md`](../../specs/evolution/conception-cible.md) §14.

## Contexte

L'[ADR-0002](adr-0002-pattern-plan.md) (invariant 14) puis l'[ADR-0007](adr-0007-cold-socle-in-force.md) (décisions 6 et 10)
faisaient commander les plans de période par le socle : valider un socle dont le froid avait changé supprimait les plans de
période pas commencés, et les lignes de règle du socle étaient propagées aux périodes à la validation. Un changement de coach
principal ou une règle retouchée en janvier coûtait donc des plannings entiers, ou changeait en silence un planning que le
gestionnaire avait déjà validé.

## Décision

1. **Chaque planning est indépendant, chaque planning vit dans sa bulle.** Les règles du planning de saison se copient dans
   une période à sa naissance, et c'est tout. Une règle ajoutée, modifiée ou supprimée dans le planning de saison après la
   naissance d'une période ne touche pas cette période. Exemple : « SM1 pas avant 20h30 » passe à 21h en janvier et est
   validée ; février, né en décembre, garde 20h30 ; Pâques, né ensuite, reçoit 21h ; rien n'est supprimé.
2. **La structure vit au-dessus de tous les plannings** : équipes, gymnases, coachs, et le coach principal de chaque équipe
   (« on ne change pas de coach, c'est pas neutre dans un club »). Le planning porte sa participation (cocher ou décocher une
   équipe ou un gymnase), ses séances, sa grille, ses règles et ses réservations. Décocher U17F dans le planning de saison ne
   touche aucune période ; un planning de période ne change jamais la structure.
3. **Un changement de structure informe les plannings, il ne les supprime jamais.** Chaque planning touché affiche « La
   structure du club a changé : ce planning est à revoir », et le gestionnaire décide de régénérer. Valider le planning de
   saison ne supprime plus aucun plan de période. Une équipe ou un gymnase créé après la naissance d'une période y arrive
   décoché, avec « à revoir ». Le message s'affiche sur le planning de saison et sur les périodes non terminées, à leur écran
   et à l'accueil ; il s'éteint à la régénération du plan, par « Ne pas retravailler le planning » ou à la validation d'une de ses versions (il n'y a plus de « J'ai vu »).
4. **Supprimer un objet de la structure** : avant, l'alerte liste tous les impacts (exemple : « Gymnase Nord : planning de
   saison (6 séances), vacances de février (2 séances), 4 matchs »). Après, chaque planning touché affiche « à revoir ». Les
   séances, créneaux et réservations de l'objet supprimé partent des plannings : une séance ne peut pas désigner un gymnase qui
   n'existe plus. Les matchs d'un gymnase supprimé sont dépointés : un match n'est pas un planning.
5. **« Garder ses créneaux de saison » retient une photo** (décision 7 du plan du chantier), prise au moment où la règle est demandée : « si après la
   saison change, je ne dois pas être impacté ». Elle vaut les séances de l'équipe dans la version en vigueur du planning
   de saison le jour du transfert (ou de l'écriture), une par (jour, heure) avec son gymnase ; elle est figée ensuite, et
   transférer de nouveau la doléance la reprend. La génération de la période émet cette photo, plus jamais les séances du
   socle relues à la génération. Exemple : demandée le 10 décembre, l'équipe est le mardi à 18 h ; la saison passe au jeudi
   en janvier ; février garde le mardi à 18 h.
6. **Restent en vigueur** : le socle froid et sa copie par version ; la porte `InForce` ; « Retravailler » ; « Valider ces
   modifications » (valider sans régénérer, exception E6) ; la copie à la naissance d'une période ; la saison suivante qui
   reprend le socle en vigueur ; l'annonce de « ce qui change » ; `SocleGuard` (aucune génération de période sans socle en
   vigueur) ; la mention « Réponse donnée avant la modification du planning de saison » sur une doléance.

## État de la réalisation

Livré (PR 1, 2, 3a et 3b du chantier [`specs/evolution/lot-conception-bulle-des-plannings.md`](../../specs/evolution/lot-conception-bulle-des-plannings.md),
quatre PR) : valider un planning de saison ne supprime aucun plan de période, n'exige aucun jeton et ne répond
plus 409 `changes_to_confirm` ; l'annonce (`validate-impact`, `pending-impact`) ne porte que `changes[].cold`,
sans liste de plannings supprimés ; « Ne pas retravailler le planning » garde le jeton de la liste vue ; une
ligne posée hors naissance d'un plan (équipe, gymnase, règle créés ensuite) naît décochée ; changer la portée d'une règle ne
touche aucune ligne de période ; raccourcir une fermeture s'annonce `shift`, jamais `vanish`.

Décision 3, livrée : la marque `schedule_plan.structure_changed_at` (servie `structureChanged`, faux pour une période
terminée au jour du club) s'écrit par `App\Plans\StructureMark` seulement, à chaque écriture de structure, quel qu'en soit l'écrivain : la suppression
d'une équipe, d'un gymnase ou d'un coach (`EntityCascadeDeleter`, donc aussi l'effacement d'une personne), la suppression d'une passerelle (`TeamLinkStateProcessor`),
la naissance décochée d'une équipe ou d'un gymnase dans un plan (`PlanComposition::ensureLines`), et l'écriture d'un champ
déclaré de la structure (listener Doctrine `StructureWriteMarkListener`, `markWhereTeamsChecked`, `markWhereVenuesChecked`,
`markWhereLinkChecked` pour la passerelle). Elle vaut pour tout plan non terminé du club et de la saison, planning de saison compris, qui a au
moins une version réussie et où l'objet est coché ; un plan jamais généré ne se marque jamais. Ne marquent pas : un
renommage, un adjoint, le destinataire des vœux seul, l'ordre seul, un rang réécrit à l'identique. La validation ne marque
plus rien : elle éteint. Elle s'éteint par « Ne pas retravailler le planning », par la validation d'une version du plan,
ou par une version réussie née au plus tard dans la même seconde que la marque (génération, transcription) — marque et
naissance se comparent à la seconde. Supprimer une version de période n'éteint pas la marque : seul un enregistrement le
fait. Hors contexte de club (commande sans `app.club_id`), rien n'est marqué ; `StructureMark::withoutMarking` rend muets
les deux seeders (`BcclSeeder`, `LoadTestClubSeeder`). `alert-seen` ne connaît plus le genre `structure_changed` (422). Décision 4, livrée : `deletion-impact` liste chaque planning touché (`plans[]`), période
terminée comprise, et sert `strong` et `confirmToken` : une suppression qui emporte quelque chose ne passe qu'avec le jeton de
l'annonce, aucune n'est refusée d'office (une équipe engagée et un gymnase aux matchs se suppriment, ces matchs redevenant « à placer »).

Rangement des règles, livré (PR 3a, aucun comportement ne change) : chaque règle (`constraint`) porte `schedule_plan_id`,
obligatoire, avec une clé composée `(schedule_plan_id, club_id)` vers `schedule_plan (id, club_id)` en `ON DELETE CASCADE`.
La migration `Version20261210120000` remplit la colonne du planning de saison de la saison (règles datées comprises) et
s'annule si une saison porte une règle sans planning de saison. Les lecteurs passent par la porte
`ConstraintRepository::permanentOfPlan` ou par une instruction qui nomme le plan, gardés par
`Architecture/PlanRulesDoorTest` ; `findByClubSeason` et `findPermanentByClubSeason` ne lisent que le planning de saison.
Le filtre des lignes froides (`coldRows`) vaut aussi pour une famille de niveau plan (`PlanStates::capture`).
`PlanBirth::copyAll` copie les règles permanentes d'un plan de période vers un plan sœur, avec les cases de passerelle.

**La passerelle est une règle de STRUCTURE de la saison, pas de planning** (lot 11, migration `Version20261217120000`) :
`TeamLink` est une famille de niveau saison, hors de toute copie de version (`#[Family(Level::SEASON, cold: [], …)]`),
sans `schedule_plan_id` ni `copied_from_id` ; l'unicité est le couple (club, saison, A, B), le plafond 50 par saison, et
le couple ne change plus après la création (422). Les matchs la lisent en direct (`TeamLinkRepository::ofSeason`), sans
passer par la copie en vigueur ni par le bandeau. Ce que chaque planning décide d'elle pour ses ENTRAÎNEMENTS est sa case,
`PlanTeamLink` (table `plan_team_link`) : une ligne par (planning, passerelle), cochée ou non, avec sa propre intensité
(`trainingIntensity` de la passerelle en est la valeur de départ) et le couple recopié ; famille froide de niveau plan,
non copiée à la naissance mais créée par `PlanComposition::ensureLines`. Une passerelle créée arrive décochée dans un
planning déjà validé, cochée dans les autres ; un planning qui naît prend, passerelle par passerelle, la case en vigueur du
planning de saison, sinon sa case de travail. La demande d'entraînement n'émet que les cases cochées, à l'intensité de la
case. « Charger » remet la case et l'intensité, jamais la passerelle (`PlanStates::UPDATED_ONLY_IN_ANY_PLAN`).

Chaque période porte ses règles et sa photo, livré (PR 3b) : `constraint` gagne
`copied_from_id` (migration `Version20261211120000`, réversible, unique par plan). `PlanBirth::copy` copie les règles
permanentes en vigueur à la naissance d'un plan de période (`venueId` nul seulement), chaque copie
portant la coche de sa source ; `PeriodConstraintSelector` et la demande de la période lisent ces copies, sous
l'identifiant de leur source (`engineId()`). `PlanComposition::settleLines` n'existe plus, `ensureLines` reste ; une règle
ajoutée, modifiée, supprimée ou datée dans le planning de saison ne touche aucune période née. Les copies
se lisent par `GET /api/constraints?schedulePlanId=` et se règlent par `PUT`/`DELETE` sur la copie, qui ne touche que cette
même copie ; il n'y a plus de route dédiée à leur coche. Le geste « Reprendre » (`PlanBirth::retakeSeasonRules`) purge les copies de règles d'un plan de période et recopie celles du planning de saison en vigueur, à la coche de la règle de saison ; les règles datées restent.
`PlanStates::restore` ne touche aucune copie de règle d'une période. La table `plan_constraint` reste, vide après conversion
(`App\Entity\PlanConstraint`, inerte) : sa suppression est une livraison ultérieure.

Décision 5, livrée : la photo vit dans le réglage de la règle (`config` : `takenOn`, `seasonSlots`), écrite par le serveur
seul (`App\Plans\SeasonSlotPhoto`) à la création de la règle (`CoachWishTransferService`, `ConstraintStateProcessor`) et
reprise quand l'équipe visée change ; un réglage reçu de l'API est ignoré. La génération n'émet que cette photo, sans
l'entrée dont le gymnase n'existe plus.

Une base d'avant la PR 3b se convertit par `app:plans:convert-period-rules` (après les migrations et
`app:plans:capture-version-states`) ; tant qu'elle n'a pas tourné, lire les règles d'un plan qui porte encore une ligne
`plan_constraint`, ou émettre une règle « garder ses créneaux » sans photo, lève en nommant la commande. Une base d'avant le
lot 11 range ses passerelles par la migration `Version20261217120000` puis `app:plans:convert-structure-links` (procédure :
`docs/ops/deploy.md`), puis (lot 12) `app:plans:convert-structure-copies`, qui ôte la structure des copies de version après avoir marqué « à revoir » les plannings dont une copie différait du jour ; site fermé jusqu'à ses quatre `--check` à 0 : aucun garde-fou applicatif ne nomme la commande si elle manque.

Décision 1, livrée pour le planning de saison (lot 6, PR 4) : le planning de saison porte lui aussi une ligne par équipe
(`plan_team`) et par gymnase (`plan_venue`, à l'identifiant calculé `PlanVenue::socleLineId`, le même dans la ligne
vivante et dans la copie de chaque version) ; `Team.isActive` et `Venue.isActive` n'ont plus ni lecteur ni écrivain
(les colonnes restent jusqu'à la PR 10 du lot 6). Les routes `GET`/`PUT /api/plan_teams` et `/api/plan_venues`
servent la case de tout plan (`?schedulePlanId=` obligatoire) et n'écrivent aucune autre ligne ; `/api/teams` et
`/api/venues` ne servent plus `isActive` (le champ reçu est ignoré). La demande du planning de saison
(`ScheduleConstraintBuilder::buildForSocle`) applique les mêmes filtres que celle d'une période. Décocher une équipe
retire dans ce plan ses réservations et ses séances verrouillées (annonce `GET /api/plan_teams/{id}/uncheck-impact`, jeton
exigé dès qu'une ligne est retirée, `Plans/TeamUncheck`) ; ses règles, la case de ses passerelles et ses groupes dorment ; réserver pour elle
est refusé 422 ; ni ses réservations ni ses séances ne partent au moteur ; `PlanBirth` ne copie pas ses réservations. Naissance d'une période : la coche, les séances et le plafond
de chaque équipe, et la coche de chaque gymnase, sont lus sur le planning de saison en vigueur
(`PlanComposition::ensureLines`) ; « Préparer la saison suivante » reprend les coches. Un plan où aucune équipe, ou
aucun gymnase, ne participe est refusé 422 au Récap et aux trois guichets de génération
(`GenerationBlockersGuard`), planning de saison compris. Limite : un gymnase sans ligne est lu coché par
`PlanComposition::uncheckedOf` et `noneChecked`.

## Conséquences

- Changer de coach principal ou valider un planning de saison ne coûte plus aucun planning de période : le coût devient un
  message « à revoir » que le gestionnaire traite quand il le décide.
- Une période ne reflète plus le planning de saison après sa naissance : l'écart est voulu, et le message ne porte que sur la
  structure.
- Le gestionnaire doit pouvoir lire, avant une suppression, la liste complète des plannings touchés.

## Alternatives considérées

- **Détruire les périodes futures à la validation (ADR-0002 inv. 14, option A)** : écarté, le coût d'un changement de
  structure dépassait celui d'un planning à revoir.
- **Suivre le socle en direct, ou propager ses lignes à la validation (ADR-0007 décisions 6 et 10)** : écarté, une période
  validée changerait sans que le gestionnaire l'ait décidé.
- **Régénérer d'office les plannings touchés** : écarté, régénérer peut déplacer sans raison des séances non verrouillées ; le
  gestionnaire décide.
