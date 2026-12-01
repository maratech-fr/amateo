# ADR-0010 — La saison dans sa bulle : la personne et le lieu appartiennent à la saison

- **Status**: accepted, réalisé — Date: 2026-11-29 (décision fondateur 2026-11-29). Remplace
  l'[ADR-0006](adr-0006-person-role-place-at-club.md) en entier.

## Contexte

L'ADR-0006 avait rangé l'identité d'un coach (nom, mail, téléphone, genre) sur une fiche `person` au club, et la
ligne `coach` de la saison n'était plus que le rôle. Le gain annoncé (corriger un téléphone une fois) ne vaut pas
son coût : une table pour une seule ligne par saison, une clé étrangère composée, une porte de lecture à traverser
partout, et une règle de conservation (« une fiche sans rôle reste ») que le fondateur a écartée. Le principe du lot
est inverse : chaque saison, comme chaque planning (ADR-0008), vit dans sa bulle et ne suit plus rien après sa
naissance.

## Décision

1. **L'identité d'un coach vit sur sa ligne de saison.** `coach` porte prénom, nom (peut être vide), mail,
   téléphone et genre (`Entity/Coach.php`, lus par `Coach::identity()` qui rend un `PersonIdentity`). La table
   `person`, `coach.person_id`, la clé composée `fk_coach_person_club`, l'unicité `uniq_coach_season_person` et
   `PersonDirectory` n'existent plus. Les identifiants de `coach` ne changent pas (le moteur ne voit aucune différence).
2. **« Préparer la saison suivante » recopie les cinq champs, puis plus aucun lien.** Exemple : Paul entraîne en
   2026-2027 et 2027-2028 : deux lignes, chacune avec son nom et son téléphone ; corriger l'une ne touche pas l'autre
   (`SeasonTransitionService::copyCoaches`).
3. **Supprimer un coach supprime son identité de la saison**, et « Charger » une version d'avant ne la ramène pas.
   Plus de fiche orpheline à balayer : `UnusedIdentitySweeper` n'existe plus.
4. **Le lieu et les trajets appartiennent aussi à la saison** : `venue` porte `address`, `latitude` et `longitude`
   (`Entity/Venue.php`) ; le temps de trajet vit par saison entre deux gymnases (`Entity/VenueTravelTime.php`, couple
   rangé `venue_a_id < venue_b_id`, deux clés composées vers `venue (id, club_id)`, RLS). « Préparer la saison
   suivante » recopie adresse, position et temps (`SeasonTransitionService::copyVenues`, `copyTravelTimes`), puis plus
   aucun lien. Exemple : Nord–Sud 12 min en 2026-2027, corrigé à 15 en 2027-2028, reste 12 en 2026-2027. « Dissocier »
   un gymnase de sa salle fédérale vide numéro fédéral, adresse, position et temps dans sa saison, sans rien créer ;
   le recalcul qui suit un déplacement ne vise que sa saison ; supprimer un gymnase annonce et emporte ses temps ; un
   gymnase recréé repart sans adresse ni temps. `place`, `place_travel_time` et `PlaceDirectory` n'existent plus.
5. **Effacer une personne désigne chacune de ses lignes de coach** (`PersonEraser::erase(clubId, coachIds)`,
   `app:people:erase --coach` répété). Une ligne du même nom non désignée n'est jamais effacée (elle peut être celle
   d'une homonyme) : la commande la nomme par identifiant, aussi en `--dry-run`. Une ligne inconnue ou d'un autre
   club : code 1, rien ne bouge.
6. **Une saison quittée ne garde que les noms** (décision 5 du fondateur) : la tâche de nuit `app:seasons:purge`
   efface les téléphones et e-mails des coachs et les adresses et positions des gymnases de la saison quittée (N-1),
   30 jours après le début de la saison en cours (`Structure/QuittedSeasonContacts::clear`, même grâce que la purge ;
   `--no-grace` l'efface aussitôt). Noms, genre, séances, plannings et trajets restent : l'ancien planning s'affiche
   encore. Un club à une seule saison n'est jamais vidé, une démonstration ne l'est qu'à la vraie date. Le drapeau
   `season.transition_data.contactsClearedAt` rend la saison sautée ensuite ; la trace d'audit
   `SEASON_CONTACTS_CLEARED` ne porte que des identifiants et des comptes.

## Conséquences

- **Une personne qui entraîne deux saisons a deux lignes, à tenir à jour chacune** : entre mai et juillet, deux
  saisons coexistent ; un mail corrigé dans la saison en cours n'est pas dans la suivante.
- **Pas de reconnaissance d'une même personne entre saisons** : seul l'effacement la demande, et le support
  désigne alors chaque ligne.
- **Le nom reste dans les demandes figées des versions déjà générées** (c'est le nom de la ligne, par identifiant) ;
  le mail et le téléphone n'y ont jamais figuré. L'effacement le remplace comme avant (`PersonEraser::PLACEHOLDER`).
- **Migrations réversibles** : `Version20261215120000` (personne) s'annule si un coach n'a pas sa fiche dans son club ;
  le retour rejoue la conversion du lot 3 (une fiche par ligne de coach, RLS et clé composée au même patron) mais ne
  reconstruit pas le partage d'une fiche entre deux saisons. `Version20261216120000` (lieu et trajets) : un lieu par
  gymnase, sans fusion (un lieu partagé devient deux), un temps entre lieux par temps de saison ; le partage d'un lieu
  entre saisons et un lieu sans gymnase ne se reconstruisent pas.
- **Corriger une adresse ne vaut que dans sa saison** : une saison déjà préparée garde l'ancienne ; un lieu sans
  gymnase (et ses temps) disparaît à la conversion.
- **L'export de portabilité du club garde les contacts** (la ligne `coach` sort dans l'export des données du club,
  décision fondateur) ; aucun autre export ne les porte.

## Alternatives écartées

- **Garder la fiche au club et ajouter un lien « même personne »** : une table et une règle de conservation de
  plus pour un besoin que le fondateur ne porte pas.
- **Une fiche « de saison » séparée de `coach`** : une table à part pour une seule ligne n'a plus de raison.

Plan d'exécution : `specs/evolution/lot-conception-6-les-gestes-et-les-ecrans.md` (avenant, A2 et A9).
