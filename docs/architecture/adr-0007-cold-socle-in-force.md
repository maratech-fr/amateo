# ADR-0007 — Le socle froid : une version en vigueur, un état de travail, une copie du froid par version

- **Status**: accepted — Date: 2026-11-28 — **remplace partiellement l'[ADR-0002](adr-0002-pattern-plan.md)** pour le cycle de
  vie du plan de SAISON (valider, retravailler, charger, ce que lisent matchs, radar et plans de période). Le modèle
  Plan → Versions → Pointeur, la grille possédée par la période, les verrous d'une période, la règle de la version
  chargée restent ceux de l'ADR-0002 ; « Retravailler » vaut pour tout plan validé, période comprise, et « Rouvrir » n'existe plus.
- **Décisions 6 et 10 remplacées par l'[ADR-0008](adr-0008-planning-bubble.md)** (2026-11-28, réalisation livrée) — valider ne supprime plus aucun plan de période, les lignes de règle ne se propagent plus aux périodes.
- **Décisions 7 et 8 amendées (lot 6, Restes) : la structure décide, le planning suit.** Un changement de structure ou de
  réglages est acquis ; aucun bouton du planning ne l'annule (« Revenir au planning en vigueur » n'existe plus), « Charger »
  ne remet que les réglages du planning, et valider adopte ce qui attend.
- Produit : [`specs/courantes/planning-lifecycle-validated.md`](../../specs/courantes/planning-lifecycle-validated.md).

## Contexte

L'ADR-0002 faisait du pointeur du plan de saison l'unique définition de « validé » et d'« en vigueur » : rouvrir le socle
remettait le pointeur à nul, détruisait les plans de période à venir et la collecte de doléances, et les matchs, le radar
et les plans de période se retrouvaient sans socle. Travailler sur le socle coûtait donc cher, même pour changer un nom.
Une version ne gardait de ses conditions qu'une photo de la seule structure (dix familles listées à la main), restaurée
par deux gestes de « Charger » qui ne disaient pas la même chose. Chaque champ saisi périmait le planning, un
renommage comme un changement de séances.

## Décision

1. **Le froid se déclare.** Chaque famille de niveau saison ou plan dit, dans `#[Family]`, ses champs froids
   (`cold`, `[]` pour « libre »), ses lignes froides (`coldRows`), si elle est une structure du club lue en direct (`structure`, ses champs déclarés ; `structureRows`, le filtre de ses lignes qui comptent) et si la
   saison suivante la reprend (`copiedToNextSeason`) ; `FamilyCatalog::coldOf()` et `::copiedToNextSeason()` les lisent
   (extension de l'[ADR-0005](adr-0005-family-declaration.md)). Un nom, un contact, un adjoint, un libellé, le véhiculé
   ou les jours maximum d'un coach, un temps de trajet sont libres ; la place d'une séance et son verrou appartiennent à la
   version, hors du froid.
2. **Toute version terminée porte la copie de son froid** (`schedule_state`, une ligne par version, cascade avec elle,
   RLS forcée ; `App\Plans\PlanStates`). Elle s'écrit dans la transaction du résultat de la génération : un échec fait
   échouer la version, sans crédit. Une retouche du planning qui écrit un réglage du plan synchronise dans la copie de la
   version chargée les seules lignes touchées.
3. **Deux mesures, une garde.** L'empreinte (« périmé ? ») ignore les clés libres. La différence de deux copies sur les seuls
   champs froids (`PlanChanges`) dit « qu'est-ce qui change, faut-il supprimer ». Chaque clé de la demande au moteur a une
   source, libre, froide ou à chaud (`EngineRequestKeySourcesTest`). Le contrat avec le moteur ne change pas.
4. **Une seule porte pour lire l'en vigueur : `App\Plans\InForce`.** Sans socle validé, elle rend les lignes de travail.
   Avec un socle validé, les familles du plan et du socle viennent de la copie de la version en vigueur (moins les lignes
   dont l'équipe, le gymnase ou le coach a disparu), le libre et le à-chaud se lisent en direct. **La structure (équipe,
   gymnase, lien équipe-coach, coach-joueur) ne se lit plus par la porte** : `App\Structure\LiveStructure::rows($clubId,
   $seasonId, F::class)` la lit du jour, club et saison en clause, tous rôles de lien équipe-coach confondus. Placement
   des matchs, radar, conflits de personnes, demande d'une période, naissance d'un plan (équipes, gymnases) et saison
   suivante la lisent ainsi ; ce qui reste par la porte est le planning (pointeur, règles, groupes, lignes de plan,
   réservations, passerelles-cases). `InForceDoorTest` refuse toute lecture de structure par la porte. La copie de
   version ne porte plus la structure (`#[Family(structure:, structureRows:)]`, `cold: []`) : le catalogue ne la compte
   plus dans la copie, et `PendingChanges::changesBetween` ne compare que les familles du plan. Une version en vigueur
   sans copie fait lever la porte. Pour ce qui reste froid, une équipe ou un gymnase « né depuis la validation » est une
   ligne vivante du plan de saison (`PlanTeam`, `PlanVenue`) qu'aucune ligne de la copie ne désigne : seule une règle ou
   une indisponibilité qui la désigne vaut aussitôt ; une règle ou une indisponibilité neuve sur une équipe ou un coach
   EXISTANT à la validation attend la validation. Exception nommée de l'architecture (`InForceDoorTest::COLD_EXCEPTIONS`) :
   `PlacedSessionPersonConflictDetector::absencesOn` lit les règles par la porte pour la version en vigueur, et par
   les règles de travail de son plan pour toute autre version du planning de saison ; les conflits et les relais d'une
   version hors vigueur se jugent avec ces règles-là.
5. **Retravailler ne détruit rien.** « Retravailler » (`POST /api/schedules/{id}/rework`) copie la version en vigueur en
   version de travail, avec sa copie d'état, son entrée figée et son empreinte, et y pose l'étoile ; le pointeur ne bouge
   pas, la copie n'a aucun effet tant qu'elle n'est pas validée. « Rouvrir » n'existe plus (`/reopen` répond 404) : « Retravailler » accepte tout plan validé, période comprise (409 si la version n'est pas
   en vigueur, relue sous le verrou du plan). Générer, régénérer, charger et importer le parc sont permis avec un socle en vigueur.
6. **Seul le froid supprime.** Valider une version compare sa copie à celle en vigueur ; un champ froid qui diffère
   supprime les plans de période PAS COMMENCÉS (critère : la date de début), après une confirmation qui porte le jeton de la
   liste vue (409 `changes_to_confirm`). Une séance déplacée figure dans la liste à titre d'information
   (`destroys: false`), un verrou n'y figure pas, et ni l'un ni l'autre ne supprime rien. La collecte de doléances des
   vacances à venir reste ; une doléance reçue avant un changement de froid (`schedule_plan.cold_changed_at`) porte une mention.
7. **« Charger » n'a qu'une définition, pour tout plan** (`POST /api/schedules/{id}/load`) : il remet les réglages du plan
   d'après la copie de la version (les seules familles de niveau PLAN : règles, grille, réservations, groupes mutualisés,
   passerelles, composition, règle de trajet ; `PlanStates::restore`), sans créer ni supprimer équipe, gymnase, coach ou
   catégorie et sans jamais remettre la structure : coach principal, coach-joueur, rang, catégorie, niveau d'une équipe,
   « divisible » d'un gymnase, noms, contacts restent ceux d'aujourd'hui. Les séances affichées sont celles de la version
   chargée, avec le coach qu'elles portaient. Il ne charge pas la version en vigueur d'un plan de SAISON (409
   `load_blocked`, la capacité `loadBlockedReason` le dit avant le clic, `LoadFeasibility::IN_FORCE_SEASON_MESSAGE`) : ce
   qui a changé depuis sa validation est acquis ; un plan de période garde « Charger » sur sa version en vigueur. Il ne
   refuse plus au motif du niveau d'une équipe engagée : rien de tel n'est remis. La passerelle (`TeamLink`) est de la
   structure, dans aucune copie : « Charger » ne remet que la case de chaque passerelle dans le plan (`PlanTeamLink`, ADR-0008), jamais la passerelle.
   Verrous pris dans l'ordre fenêtres du club → saison → entrée ; « génération en cours » et le motif sont relus dessous.
8. **Exception E6 à « seule la version chargée se modifie » (ADR-0002), sans bouton d'annulation.** Un changement fait hors
   du planning s'accepte tel quel : le bandeau du planning en vigueur ne propose que « Ne pas retravailler le planning »
   (`POST /api/schedule_plans/{id}/apply-pending-changes`, `PendingChanges::apply`) et « Retravailler » ; « Revenir au
   planning en vigueur » et « Régénérer » n'y sont plus. `apply` est le SEUL écrivain de la version en vigueur hors
   validation, et n'écrit que sa copie du froid, le coach de ses séances (`SessionCoaches::align`, contre sa RÉFÉRENCE : les liens `TEAM_COACH` de principal de son entrée figée ; une séance dont le titulaire en était un et ne l'est plus passe au principal du jour de son équipe ; jamais une séance sans coach, un groupe tenu par le coach d'un autre membre, un verrou, un adjoint),
   son entrée figée et son empreinte (le geste vaut pour tout plan validé, période comprise ; « Retravailler » et la validation alignent de même, la copie née alignée). Déplacer une séance n'inscrit plus un coach non validé : une séance sans coach reste sans coach ; l'affichage (grille, export, conflits) garde ses replis pour une séance sans coach. Aucune séance ne change de place, de jour, d'heure, de gymnase ni de
   verrou ; aucune version ne naît ; les guichets de retouche restent refusés sur la version en vigueur. Il est refusé
   tant qu'une version de travail est ouverte (409 `work_version_open`, jugé sous le verrou, la version chargée lue par
   `SchedulePlanProvisioner::lockSourceScheduleIdOfPlan`). **Valider une version de travail adopte aussi ce qui attend**
   (la même routine, même transaction : `ValidateScheduleController`, `PendingChanges::apply`), et
   `validate-impact` compare l'état de travail du jour : « Rien ne change » n'existe plus, rien ne reste en attente après
   la validation. Un contrôle d'incohérences par le verdict du moteur précède la confirmation
   (`InForceCoherence` : demandes de 50 séances au plus, six au plus ; au-delà, ou sur un refus ou un délai du moteur,
   « non concluant ») ; il avertit, il ne bloque pas.
9. **La saison suivante reprend le socle en vigueur**, par la déclaration : une routine par famille déclarée reprise
   (`SeasonTransitionService::ROUTINES`, gardée par `FamilyDeclarationSweepTest`), source = la copie de la version en
   vigueur, ou l'état de travail si rien n'a été validé ; équipes, gymnases, liens équipe-coach et coachs-joueurs se
   recopient du jour (`LiveStructure`). Réservations (libres avec leur libellé), règles de
   bien-être, cran de la règle de trajet, grille et composition suivent ; les passerelles de structure se recopient du jour
   (`TeamLinkRepository::ofSeason`), leur case et leur intensité depuis la version en vigueur, sinon de travail ; les groupes mutualisés et l'entente ne suivent pas.
10. **Les lignes de règle des périodes suivent le socle en vigueur**, propagées à la validation
    (`PlanComposition::propagateSocleChanges`), jamais à la saisie.

## Conséquences

- Ce que le gestionnaire voit changer : retravailler et valider un renommage ne détruit plus rien ; valider un changement de
  coach principal ne supprime aucun plan de période (ADR-0008 : les plannings touchés affichent « à revoir ») ; régénérer
  sans rien changer ne supprime rien.
- Une copie de version ne se répare pas après coup : une version née sans copie ne se charge pas, et la porte lève si elle est en vigueur. Les versions
  d'avant la migration, validées ou chargées, ont été capturées par `app:plans:capture-version-states` (`--check` bloque).
- Limites assumées : après « Charger », un créneau peut garder une capacité que le gymnase n'a plus (le moteur lit la capacité du gymnase) ; le coach principal reste rangé à la saison (`team_coach`, déclaré froid du socle) alors que les règles
  permanentes vivent dans leur plan et les passerelles dans la structure (ADR-0008) ; aucune clé étrangère vers équipe ni gymnase tant que le lot des gestes
  et écrans n'en pose pas ; le contrôle d'incohérences ne voit ni les préférences souples ni la qualité du planning ; l'entrée
  figée d'une version en vigueur, après « Valider ces modifications », décrit l'état adopté et non plus la demande de sa génération.

## Alternatives considérées

- **Rouvrir le pointeur et détruire, comme avant** : écarté, le coût de travailler sur le socle dépassait celui d'une erreur.
- **Obliger à régénérer pour faire valoir un changement de coach** : écarté, régénérer peut déplacer sans raison des séances
  non verrouillées.
- **Lire les réglages vivants comme en vigueur** : écarté, aucun réglage ne doit valoir avant validation (la structure,
  elle, se lit du jour).
- **Garder la photo de structure** : écarté, deux définitions de « Charger » et dix familles listées à la main.
