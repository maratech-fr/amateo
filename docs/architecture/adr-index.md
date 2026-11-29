# Architecture Decision Records — Index

This index is the entry point for the repo's ADRs; add one numbered file per structural decision as it is made (or back-filled), and link it from the table below.

## Convention
- File: `docs/architecture/adr-NNNN-short-title.md` (zero-padded, incrementing).
- Status: `proposed` · `accepted` · `superseded by adr-XXXX` · `deprecated`.
- An ADR is warranted when a decision is **structural** (boundaries, data model, cross-zone contract, security model, infra topology) — not for routine changes.

## Template
```
# ADR-NNNN — <title>
- Status: <proposed|accepted|…>   Date: <YYYY-MM-DD>
- Context: <forces, constraints, what made this a decision>
- Decision: <what was chosen>
- Consequences: <trade-offs, follow-ups, what this rules out>
- Alternatives considered: <options + why rejected>
```

## Index
| ADR | Title | Status |
|-----|-------|--------|
| [ADR-0001](adr-0001-single-pass-solve.md) | Single-pass solve, no silent fallback | Accepted — amended: a two-phase lexicographic optimisation (placement, then chaining, adaptive budget/workers) plus two tie-break tiers (stability, proximity to the previous placement) order among feasible solutions — none of it ever relaxes a HARD constraint; amended 2026-10-30: the ONE named exception « la réservation gagne » — a HARD lock that contradicts a rule wins (best-effort third solve gated by a causality probe, 60 s, rule named `rule_sacrificed` / `blocked_by_reservation`), without a lock the explained failure stays |
| [ADR-0002](adr-0002-pattern-plan.md) | Pattern « Plan » : un plan nommé, des versions, un pointeur | Accepted, **partiellement remplacé par [ADR-0007](adr-0007-cold-socle-in-force.md)** (cycle de vie du plan de SAISON : valider/rouvrir, photo, « Charger », ce que détruit une validation) — amended : le Plan (SEASON/CLOSURE/HOLIDAY) porte le nom, les versions (`Schedule`) et le pointeur choisi ; une période POSSÈDE sa grille de gymnases et ses 4 règles de bien-être en COPIE (jamais union) ; deux plans ne se chevauchent jamais (le SEGMENT en est l'unité hors socle) ; reprendre le socle détruit tout plan de période pas encore commencée (invariant 14 remplacé par l'[ADR-0008](adr-0008-planning-bubble.md)) ; les verrous HARD d'une période SURVIVENT à « Régénérer » (version SOURCE du plan, pointeur `lock_source_schedule_id`, « Charger » pour une période) ; seule la version CHARGÉE d'un plan se modifie, se valide et part au moteur (amendement 2026-11-03) ; une fermeture de gymnase est UN fait, enregistrer une fermeture retire les verrous HARD et réservations qu'elle met hors de portée dans les plans de période (socle jamais touché, audité), capture inversée des plannings (amendement 2026-11-02) |
| [ADR-0003](adr-0003-match-placement-solve.md) | Le solve de placement des matchs : second problème engine (`/place-matches`), rail asynchrone (Messenger, découpage semaine ISO, budget par semaine), best-effort à poids dominant, ancres `placementSource` | Accepted (2026-08-03, P1-4 PR D) — amended 2026-10-04 : rail synchrone → asynchrone, solve découpé semaine par semaine (ENG-50), solve en processus fils jetable (ENG-49), 3ᵉ topic Mercure `/clubs/{clubId}/placement` |
| [ADR-0004](adr-0004-period-plan-birth-as-socle-copy.md) | L'adaptation naît comme une COPIE du socle : la V1 d'un plan de période transcrit (sans solveur) la version pointée du socle, filtrée de la sélection de période ; verrous HARD révocables, pas de pointage auto, réduction déterministe | Accepted — point « revalider le socle détruit la copie » remplacé par l'[ADR-0008](adr-0008-planning-bubble.md) ; amended : un solve PARTIEL comble les séances « à replacer » (référence socle au moteur), la transcription devient le défaut à l'arrivée sur une fermeture vierge (HOLIDAY exclu), et une route de lecture nomme les écarts (déplacée/non replacée) vs le socle |
| [ADR-0005](adr-0005-family-declaration.md) | Déclaration unique des familles : chaque entité déclare sa famille (`#[Family]`) et chaque colonne `guid` ce qu'elle désigne (`#[RefersTo]`) ; `FamilyCatalog` en est la maison unique, `SeasonDataPurger` et `ErasedClubPurger` le lisent et ne tiennent plus de liste | Accepted |
| [ADR-0006](adr-0006-person-role-place-at-club.md) | Personne, rôle et lieu au club : l'identité (nom, mail, téléphone, genre) vit une fois, au club (`person`) ; `coach` reste le RÔLE d'une saison et la pointe par une clé étrangère COMPOSÉE `(person_id, club_id)` ; une seule porte de lecture (`PersonDirectory`) ; une fiche sans rôle reste jusqu'à la purge de sa saison ; le lieu (`place`, adresse et position d'un gymnase) suit le même patron, `venue.place_id` COMPOSÉE | Accepted — personne et lieu en place ; les trajets entre lieux, même patron, pas encore livrés |
| [ADR-0007](adr-0007-cold-socle-in-force.md) | Le socle froid : une version en vigueur lue par une seule porte (`InForce`), un état de travail, une copie du froid par version (`schedule_state`), « Retravailler » à la place de « Rouvrir » pour le plan de saison, seul le froid supprime les plans de période pas commencés, « Valider ces modifications » sans régénérer (exception nommée E6), la saison suivante reprend le socle en vigueur par la déclaration | Accepted (2026-11-28) — remplace partiellement l'ADR-0002 ; **décisions 6 et 10 remplacées par l'[ADR-0008](adr-0008-planning-bubble.md)** |
| [ADR-0008](adr-0008-planning-bubble.md) | Chaque planning vit dans sa bulle : une période copie les règles du planning de saison à sa naissance et ne les suit plus ; la structure (équipes, gymnases, coachs, coach principal) vit au-dessus de tous les plannings et les INFORME (« à revoir »), elle ne supprime jamais un plan de période ; « garder ses créneaux de saison » retient une photo prise à la demande | Accepted (2026-11-28), réalisation livrée — remplace les décisions 6 et 10 de l'ADR-0007, l'invariant 14 de l'ADR-0002 et le point de destruction de l'ADR-0004 |
| [ADR-0009](adr-0009-one-rule-vocabulary.md) | Un vocabulaire d'intensité (`RuleIntensity`, le moteur garde `MANDATORY` traduit en un point), le trajet rangé parmi les réglages de règles (une ligne `travelTime` par plan), une lecture par sorte de règle de match, un seul porteur pour le jour de match (l'habitude) et pour le gymnase imposé (la règle) | Accepted (2026-11-29), réalisation livrée — précise l'ADR-0002 |

*Non-ADR hosted here*: [`constraint-matrix.md`](constraint-matrix.md) — the UI ↔ engine constraint matrix (structuring axis §7.1 "constraint semantics"), including why a HARD lock overrides an entered HARD constraint and how it now says so.

## Candidate decisions to formalize
These are existing, load-bearing decisions found during onboarding that are currently implicit. Promote to ADRs when touched (do not invent rationale retroactively without confirming intent):

1. **Multi-tenant isolation = Doctrine `TenantFilter` + `ClubUser` membership check + PostgreSQL RLS** (GUC `app.club_id` set through `set_config`, session-scoped — **never `SET LOCAL`**, which is a no-op outside a transaction). Security-critical, guarded by `TenantIsolationTest` and `RlsIsolationTest`. Refs: `backend/docs/TENANT.md`, `backend/docs/RLS.md`, `../security/rls.md`.
2. **Backend↔engine contract is hand-synced (no codegen)**, versioned via `engine/CONTRACT_VERSION`, guarded by `ContractSchemaTest`. Why no codegen?
3. **Async generation via Symfony Messenger + Redis + per-club lock**, progress over Mercure (`club:{id}:schedule:{id}`). Why this topology over synchronous generation.
*Formalized / resolved:* the two-pass fallback decision, the **solver budget** (adaptive 60/180/600 s tiers, the payload's `solver_timeout_seconds` acting as a ceiling only, plus the generation-complexity cap) → [ADR-0001](adr-0001-single-pass-solve.md); the Rector 8.3-vs-8.4 mismatch was fixed in code (Rector now targets 8.4), not via ADR — see roadmap §Dette (B1, résolu).
