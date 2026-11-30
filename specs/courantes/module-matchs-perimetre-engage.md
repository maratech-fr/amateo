# Module matchs (FFBB) — le périmètre engagé

> `TeamEngagementGuard` : ce qu'un match engage sur l'équipe et sur le gymnase. Découpé
> mécaniquement de [`module-matchs.md`](module-matchs.md) (ancien §11), plafond `DocSizeCeilingTest`.

## 11. Le périmètre engagé (`TeamEngagementGuard`)

Valider le planning valide aussi un périmètre : les équipes qui font de la compétition. **Engagée**
= porte au moins un `Fixture`, quel qu'en soit le statut (l'import crée tout en `UNPLACED` —
filtrer sur le statut serait inerte au moment précis où la garde doit mordre). Sur une équipe
engagée : changement de `Team.level` par le **PUT générique** → **409, sans
exception sur ce chemin** (le niveau est repris par la copie d'état d'une version) ;
nom/créneaux/gymnase/`isActive`/`priorityTierId` restent libres. **La suppression n'est plus
refusée** (lot 6, PR 2, ADR-0008 décision 4) : une équipe engagée se supprime, ses matchs et son
engagement avec elle, mais seulement en confirmant l'annonce de la suppression (jeton
`?confirm=`, voir § ci-dessous) ; son niveau reste figé. La règle du niveau vit à un seul endroit
(`TeamEngagementGuard`, `TeamResource.isEngaged`) ; les purges de masse la contournent par
construction ; « Charger » ne supprime aucune équipe, et `LoadFeasibility` refuse en 409 `load_blocked` le
chargement d'une version dont la copie rendrait à une équipe engagée un autre niveau.

**Exception nommée, un seul chemin** : le confirm d'appariement FFBB
(`POST /api/ffbb/engagements/confirm`) peut écrire `Team.level` sur une équipe engagée — « le niveau
d'une équipe JEUNE suit son engagement FFBB » (détail § « Engagements FFBB » ci-dessus) — mais
seulement sur clic explicite du gestionnaire, et toujours la valeur RE-DÉDUITE côté serveur (jamais
un niveau fourni par le client). La garde générique reste souveraine partout ailleurs, PUT compris.

**Supprimer une équipe ou un gymnase qui porte des matchs : forte, jamais refusée** (lot 6, PR 2).
`GET …/deletion-impact` annonce `strong` (la suppression emporte quelque chose : une ligne, un
planning touché ou un match ; la seule ligne de participation de l'objet ne compte pas) et
`confirmToken` ; `DELETE …?confirm=<jeton>` l'exige quand `strong`, sinon 409 `impact_to_confirm`
avec l'annonce à jour, rien d'écrit (détail : `backend-controllers.md`
§ `/api/venues/{id}/deletion-impact`). Un gymnase qui accueille des matchs se supprime :
`FixtureVenueLossStep` (dans `CascadePlan::forVenue`) dépointe **tous** les matchs qui le désignent,
joués, saisis et importés non placés compris, par `FixtureVenueLossMarker::markWith` — « à placer »,
salle perdue, date et heure gardées, suivi fédéral « à saisir » ; aucun match ne disparaît ni ne garde
la salle supprimée. L'annonce dit combien (`placedFixtures`, ligne `venue_fixture`), combien sont à
re-soumettre (`declaredFixtures`) et combien sont déjà joués au jour du club (`playedFixtures`). Un
`PUT /api/fixtures/{id}` qui viderait `venueId` d'un domicile `PLACED`/`SUBMITTED`/`VALIDATED` SANS le
repasser `UNPLACED` dans le MÊME geste reste refusé (`FixtureStateProcessor`, 422).

Le foyer `FixtureVenueLossMarker` a **deux** gâchettes : la suppression d'un gymnase (ci-dessus) et
la VALIDATION d'un planning
(`GET /api/schedules/{id}/validate-impact` annonce `{orphanedFixtures, declaredOrphanedFixtures}`
avant confirmation ; `POST …/validate` dépointe exactement ce que l'impact a annoncé — même
prédicat `OrphanedFixtureFinder`, parité par construction). L'exploration (« Charger cette
version ») ne dépointe **toujours rien** — un match dont le gymnase est absent de la photo survit
intact, nommant un `venueId` transitoirement pendouillant, résorbé seulement à la validation
suivante. Une équipe dont un match est dépointé reste engagée (le match existe toujours).
