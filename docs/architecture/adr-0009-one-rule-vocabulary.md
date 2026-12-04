# ADR-0009 — Un vocabulaire d'intensité, le trajet parmi les réglages, un seul porteur par champ d'équipe

- **Status**: accepted — Date: 2026-11-29 — réalisation livrée sur `lot/conception` (lot 9, plan
  [`specs/evolution/lot-conception-9-les-regles.md`](../../specs/evolution/lot-conception-9-les-regles.md)).
  **Précise** l'[ADR-0002](adr-0002-pattern-plan.md) (la règle de trajet est une ligne du plan, comme les règles de
  bien-être) sans le remplacer.
- Comportement : [`backend/docs/constraints.md`](../../backend/docs/constraints.md) et
  [`backend/docs/generation-flow.md`](../../backend/docs/generation-flow.md).

## Contexte

Le même mot d'intensité s'écrivait de quatre façons (contrainte, règle de match, passerelle, règle de bien-être, trajet), la
règle de trajet vivait dans une table à elle, propre à la saison et lue par repli par chaque période, et deux champs de
l'équipe (`matchDay`, `forcedVenueId`) doublaient l'habitude de match et la règle « impose ce gymnase » : deux porteurs
pour une même vérité, qui pouvaient se contredire sans que personne ne le voie.

## Décision

1. **Un seul vocabulaire d'intensité : `App\Enum\RuleIntensity`** (`HARD`, `PREFERRED`, `OFF`). « Éteint » n'existe que pour
   les réglages de règle (bien-être, trajet) ; une contrainte, une règle de match et une passerelle n'acceptent que
   `withoutOff()`, et l'API refuse le reste en 422. Le moteur garde son mot `MANDATORY` pour le trajet et les passerelles
   obligatoires : seule `RuleIntensity::engineValue()` traduit, à l'émission et dans l'empreinte d'une version. Cinq
   colonnes sont fermées par un CHECK. `LockLevel` reste à part : un verrou n'est pas l'intensité d'une règle.
2. **Le trajet rejoint les réglages de règles, une ligne par plan.** C'est la ligne `travelTime` d'`implicit_rule_setting`
   (`ImplicitRuleSetting::TRAVEL_KEY`), hors de l'énumération `ImplicitRuleKey` : les parcours des règles de bien-être
   restent aveugles à elle. Un plan de période sans ligne de trajet est un cas impossible, jamais un repli sur la saison
   (ADR-0008). La saison suivante reprend la ligne du plan de saison en vigueur en entier (cran, battement, temps par défaut).
3. **Une lecture par sorte de règle de match** : `MatchConstraintRepository::kickoffRules()`,
   `forbiddenVenuesByTeam()` et `coachUnavailabilities()`, appelées par la demande de placement, le radar et l'alerte de
   cohérence. La règle de match garde ses colonnes (une famille à part, pas une contrainte).
4. **Le jour de match n'a qu'un porteur, l'habitude de match** : sans habitude, aucun jour ne part au moteur
   (`ScheduleConstraintBuilder::deriveMatchDay`). **Le gymnase imposé n'en a qu'un, la règle « impose ce gymnase »**
   (FACILITY `forcedVenueId`, HARD). `Team.matchDay` et `Team.forcedVenueId` n'existent plus ; l'API des équipes ignore ces
   deux champs s'ils sont envoyés, sans les refuser.
5. **Le contrat avec le moteur ne change pas.** La clé `teams[].forcedVenueId` reste dans la demande, toujours nulle, jusqu'au
   prochain changement de `CONTRACT_VERSION` ; il la retirera avec sa lecture côté moteur.

## Conséquences

- Les migrations de ce lot sont irréversibles et s'annulent sur des données hors attendu (valeur d'intensité hors liste,
  plan de période sans ligne de bien-être, équipe avec un jour de match sans habitude ou un gymnase imposé en colonne) :
  elles refusent plutôt que de perdre une valeur. Les mesures correspondantes se refont juste avant la mise en production.
- Un script qui envoie `matchDay` ou `forcedVenueId` n'est pas refusé : le champ est ignoré.
- Le moteur garde deux mots pour « dur » (`HARD`, `MANDATORY`) tant que son contrat ne change pas.
