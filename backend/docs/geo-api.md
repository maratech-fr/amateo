# API géo — routes externes consommées

> Répertoire des endpoints externes **géo** utilisés par le backend — deuxième famille de sorties
> non-FFBB après `ffbb-api.md` (même patron : liste blanche de hosts codés en dur, SSRF-safe,
> confinés). Ces deux fournisseurs sont **publics, gratuits, sans clé, et 🇫🇷** (cohérence RGPD).
> Toute route ajoutée ici doit rester dans la liste blanche de hosts des clients.

## Hosts (liste blanche — aucun autre host autorisé)

| Host | Rôle | Client |
|------|------|--------|
| `https://api-adresse.data.gouv.fr` | Base Adresse Nationale (BAN) — géocodage adresse → lat/long | `App\Service\Geo\BanGeocodingClient` |
| `https://data.geopf.fr` | Géoplateforme IGN — itinéraires (temps de trajet) | `App\Service\Geo\IgnRoutingClient` |

> ⚠️ Ces deux hosts sont **codés en dur**, jamais dérivés d'un input utilisateur. Redirects
> désactivés (`max_redirects: 0`) sur les deux clients : un endpoint compromis ne peut pas rebondir
> vers une adresse interne. Timeout serré (5 s) par appel. **Réponse plafonnée à 1 Mio**
> (`MAX_RESPONSE_BYTES`, `on_progress` avorte le téléchargement au-delà) — une réponse d'un ordre
> de grandeur au-dessus de la taille normale (quelques Kio) signale un endpoint compromis ou
> déréglé, jamais lue en entier. Le dépassement PROPAGE côté BAN (panne transport, le contrôleur en
> fait un 502 best-effort) et résout `null` best-effort côté IGN (tombe dans le catch transport
> existant).

## 1. Géocoder une adresse (BAN)

```
GET https://api-adresse.data.gouv.fr/search/?q={adresse}&limit={1..5}
Headers:
  Accept: application/json
```

- Gratuit, public, sans clé. Requête validée AVANT tout appel (3 à 200 caractères, sinon `[]` sans
  réseau — `BanGeocodingClient::isValidQuery`).
- Réponse GeoJSON : coordonnées en `[longitude, latitude]` (ordre inversé, mappé explicitement —
  `BanGeocodingClient::mapFeature`).
- Champs re-servis au frontend, **jamais le hit brut** : `{label, latitude, longitude, score,
  type}`. `type` (BAN `properties.type` : `housenumber`|`street`|`locality`|`municipality`, lot E
  2026-09-30) est la PRÉCISION du point — le front avertit « Position approximative (rue entière) —
  ajoutez le numéro » sur un candidat qui n'est pas `housenumber`
  (`BanGeocodingClient::mapFeature`).

**Proxy backend** : `GET /api/geocode?q=` (`GeocodeController`) — réservé au gestionnaire (déclaration d'accès,
contrôle central : 403 pour un Membre avant le contrôleur), 422 si la requête est vide/malformée, 502 nommé si le
service est indisponible (best-effort : jamais un formulaire cassé). Le frontend n'appelle jamais
directement api-adresse.data.gouv.fr (frontière §2 de `CLAUDE.md`). **Primitive front partagée** :
`AddressGeocodeField` (`frontend/src/shared/components/ui/
address-geocode-field.tsx`, [`frontend/docs/frontend-components.md`](../../frontend/docs/frontend-components.md) §3) — saisie ≥3 caractères → « Localiser »
(consomme `GET /api/geocode`) → liste de candidats (`label`, sans le score chiffré : le premier
porte « Recommandé », un score < 0.4 porte « correspondance approximative ») → clic remonte le
candidat FÉDÉRAL choisi au caller via `onPick`, jamais d'écriture avant le clic. Deux consommateurs :
- **`VenueGeocodeField`** (`frontend/src/features/wizard/steps/VenueGeocodeField.tsx`, wrapper
  mince) — fiche d'un gymnase de l'étape Gymnases, écrit
  `address`+`latitude`+`longitude` sur le gymnase (PUT partiel, qui les écrit sur la ligne `venue` de sa saison ; coordonnées du candidat client).
  Détail écran : `frontend/docs/frontend-wizard.md` §Gymnases.
- **`ClubSiegeSubsection`** (`frontend/src/features/club/ClubPage.tsx`) — section « Siège du club »
  de la page Club, écrit via `PATCH /api/club/siege` (`ClubSiegeController`, § ci-dessous) qui
  RE-géocode côté serveur au lieu de faire confiance aux coordonnées du candidat (patron SEC-15,
  divergent de `VenueGeocodeField`).

Les deux gardent le même comportement « jamais d'écrasement silencieux » : un point déjà géolocalisé
s'affiche « Localisé »/« Siège localisé » et ne réécrit rien tant que « Modifier l'adresse » n'est
pas cliqué explicitement.

### 1bis. Poser le siège du club (`PATCH /api/club/siege`)

Le corps ne porte **que du texte d'adresse** (`address`/`postalCode`/`city`, concaténés) —
`ClubSiegeController` re-géocode via `BanGeocodingClient::geocodeTop` (le MEILLEUR candidat
structuré : `{label, postalCode, city, latitude, longitude}`) et écrit adresse/CP/ville/lat/lon
depuis **SON** hit fédéral, jamais depuis une latitude/longitude que le corps porterait (patron
SEC-15, même famille que `OpponentTravelResolver::resolveFederalVenue` sur le catalogue PARTAGÉ des
gymnases adverses — le lien tenant `OpponentVenueLink`, lui, garde les coordonnées choisies par le
club, § « Table TENANT `OpponentVenueLink` » de `module-matchs-modele-donnees.md`) : le front n'envoie que le `label` du
candidat choisi dans `AddressGeocodeField`, mais une requête forgée directement sur la route ne
pourrait de toute façon pas imposer de coordonnées. Management-gated (SEC-07) ; 422 « adresse
introuvable » (aucun candidat), 502 (BAN muette). Réponse `{address, postalCode, city, geolocated}`
— `geolocated` reflète l'état réel (`latitude`/`longitude` non nuls), jamais recalculé côté front.
`GET /api/opponents/travel` (module matchs) sert un champ additif `clubGeolocated` dérivé de la même
vérité, consommé par `useClubGeolocated()` pour le bandeau « Trajets indisponibles » de l'onglet
« Adversaires » (`/matchs/adversaires`) — voir `specs/courantes/module-matchs-adversaires.md` § Écran
Adversaires.

### 1ter. Retrouver une adresse depuis des coordonnées (reverse-geocoding, P4-271)

```
GET https://api-adresse.data.gouv.fr/reverse/?lat={lat}&lon={lon}
Headers:
  Accept: application/json
```

Même hôte, mêmes garde-fous SSRF (host fixe, `max_redirects: 0`, timeout 5 s, réponse plafonnée à
1 Mio) que la recherche ci-dessus — `BanGeocodingClient::reverse`. Coordonnées validées en plage
AVANT tout appel (`BanGeocodingClient::isValidCoordinate`, lat ∈ [-90,90], lon ∈ [-180,180]) ;
best-effort intégral : `null` sur un échec réseau, une réponse vide ou sans feature exploitable —
**jamais** d'exception propagée. **Aucune écriture** : le libellé retrouvé sert à l'AFFICHAGE
seul, jamais persisté.

**Proxy backend** : `GET /api/geocode/reverse?lat=&lon=` (`GeocodeController::reverse`) —
management-gated (SEC-07), 422 sur des coordonnées non numériques ou hors bornes. Rend
`{label: string|null}`.

**Consommateur front** : `AddressGeocodeField` (vue repliée, § ci-dessus) — quand un point porte
des coordonnées mais aucune adresse saisie (siège/gymnase posé par le seed ou la FFBB),
`useReverseGeocode` appelle cette route et affiche « Adresse retrouvée : {libellé} » à la place
d'une adresse saisie ; sans résultat, « Adresse inconnue ». Un lien « Voir sur la carte »
(OpenStreetMap, `?mlat=&mlon=#map=18/{lat}/{lon}`) accompagne tout point géolocalisé, saisi ou
retrouvé.

### 1quater. Saisir les coordonnées à la main (lot E, 2026-09-30)

Aucune route dédiée — un geste **entièrement front** (`shared/lib/parseCoordinates.ts`) qui
alimente la MÊME mutation que « Localiser » (mêmes effets de bord, dont le recalcul async des
trajets § ci-dessous), en effaçant l'adresse. Affordance « Saisir les coordonnées » de
`AddressGeocodeField`, offerte seulement si le caller passe `onManualCoords` (`VenueGeocodeField`
— pas le siège du club). Reconnaît trois formats : un couple nu « 45.76799, 4.88853 » (virgule,
point-virgule ou espace), un lien OpenStreetMap (`?mlat=&mlon=` ou `#map=z/lat/lon`), un lien
Google Maps (`@lat,lon`) — bornes validées côté client (`parseCoordinates`, lat ∈ [-90,90], lon ∈
[-180,180]) **et** re-validées côté serveur (`VenueInput`, `Assert\Range`, **422** sur une entrée
hors bornes ou non numérique — le geste accepte une saisie utilisateur, jamais stockée sans
contrôle). Affichage replié : « Position saisie à la main » (au lieu du libellé `statusWord`
générique), adresse effacée donc RETROUVÉE par reverse-geocoding (§ 1ter) si des coordonnées
existent, lien « Voir sur la carte ».

## 2. Itinéraire (temps de trajet) — IGN Géoplateforme

```
GET https://data.geopf.fr/navigation/itineraire
  ?resource=bdtopo-valhalla&profile={car|pedestrian}&optimization=fastest
  &start={lon},{lat}&end={lon},{lat}
Headers:
  Accept: application/json
```

- Gratuit, sans clé. Mesuré en vie le 2026-08-26 : ~140-230 ms par appel.
- ⚠ **Ressource = `bdtopo-valhalla`** (`IgnRoutingClient::RESOURCE`, figée par `IgnRoutingClientTest`).
  IGN a **retiré `bdtopo-osrm`** (404 constaté le 27/10/2026 dans les journaux worker prod ; sonde
  directe : `resource=bdtopo-osrm` → 400 « Parameter 'resource' is invalid »). `bdtopo-valhalla`
  sert les **mêmes champs** `duration` (s) / `distance` (m) — aucune autre adaptation.
- Profils utilisés : **`car`** et **`pedestrian`** seulement. ⚠ **`bike` rend 400** — ne jamais
  l'utiliser (`IgnRoutingClient::PROFILE_CAR`/`PROFILE_PEDESTRIAN`, aucune troisième constante).
- Coordonnées **validées en plage** (lat ∈ [-90,90], lon ∈ [-180,180]) et **formatées
  serveur-side** (`sprintf('%.6F,%.6F', ...)` — jamais une chaîne utilisateur dans l'URL, jamais un
  séparateur décimal locale-dépendant).
- `duration` de la réponse (en **secondes**) → arrondie **au-dessus** à la minute
  (`IgnRoutingClient::readMinutes`) ; `distance` en **mètres**, désormais **CONSOMMÉE** (décision
  fondateur 2026-09-30) — `travelMinutesBatch` renvoie les deux (`minutes`/`meters` par clé) et
  `VenueTravelTimeAutofillService::finalizeMinutes` dérive le temps à vélo du profil `pedestrian`
  depuis `meters` (`ceil(m / 250) + 5`, § « L'autofill de la matrice », profil `car` inchangé —
  `duration` directe).
- Best-effort par appel : une coordonnée hors plage, une réponse sans `duration` numérique, ou un
  échec de transport rendent `null` — jamais une exception qui casserait le lot.

**Consommateurs backend** : `VenueTravelTimeAutofillService` (matrice ENTRAÎNEMENT gym→gym, en lot)
**et** `OpponentTravelResolver` (trajet MATCHS siège club ↔ gymnase adverse apparié — le lieu vient
du lien tenant `OpponentVenueLink`, le trajet lui-même n'est pas stocké par ligne, seulement dans le
cache constant ci-dessous) — même client `IgnRoutingClient`, même confinement SSRF. Pas de proxy
`GET` individuel exposé. Les deux passent d'abord par le cache club-scoped et le calcul ne tourne
pas sur le rail synchrone (§ Calcul asynchrone).

**PACING (mesuré)** : l'endpoint rend `x-ratelimit-limit-second: 1` et un **429** au bout de ~9
appels rapprochés — `IgnRoutingClient` PACE chaque requête à **1/s** sur l'horloge injectée
(`ClockInterface`, `IgnRoutingClient::pace`, dernier dispatch mémorisé) : un appel trop tôt `sleep`
la différence. Un 429 est rejoué (`Retry-After` sinon 1 s) jusqu'à **3** tentatives avant de rendre
`null`, chaque échec journalisé (`logger->warning`, statut + tentative). Le lot
(`travelMinutesBatch`) est SÉRIEL — le paramètre `$concurrency` de sa signature est ignoré : le
quota 1/s rend la concurrence contre-productive (elle ne gagnerait que des 429) — même budget mural
(`BATCH_BUDGET_SECONDS`) et même distinction `budgetExceededKeys` par paire non atteinte.

⚠ **`Retry-After` HONORÉ, mais plafonné à 5 s** (`MAX_RETRY_AFTER_SECONDS`) : au-delà, la paire est
**abandonnée** (`null` + warning « réessai différé, paire
abandonnée ») plutôt que de `sleep` la valeur reçue — un `Retry-After: 3600` endormirait le worker
UNIQUE et dépasserait de toute façon le plafond HTTP 60 s du rail synchrone
(`carMinutesFromClub`/auto-locate). Le pire cas par paire reste donc borné à quelques dizaines de
secondes (pacing 1 s + réessais bornés + timeout 5 s, jamais l'heure) — cité par le commentaire du
TTL du verrou (`ComputeTravelTimesHandler::LOCK_TTL_MARGIN_SECONDS`).

### Cache de trajets club-scoped (`ClubTravelCache`)

Un trajet routier est une **CONSTANTE** : deux coordonnées (arrondies à 5 décimales, ~1 m) et un
profil (voiture, ou `pedestrian` — la clé technique porte désormais le temps à VÉLO/trottinette
dérivé, § « L'autofill », décision fondateur 2026-09-30 ; seul `VenueTravelTimeAutofillService` lit
ce profil, `OpponentTravelResolver` reste `car` seul — pas de collision de clé) ne changent jamais
de durée. `App\Entity\ClubTravelCache` (table
`club_travel_cache`, **tenant, RLS FORCE** — les coordonnées croisées trahiraient le siège d'un club
précis) tient donc, **club-scoped mais SANS saison**, la clé
`(club, profil, origin_lat, origin_lon, dest_lat, dest_lon)` → minutes. `minutes` est NON NULL : un
échec IGN n'entre jamais au cache (il pourrait réussir plus tard).

`App\Service\Geo\TravelTimeCache` (lookup/store) est branché **cache-first** sur les 4 consommateurs
IGN : `OpponentTravelResolver`, `carMinutesFromClub`, `OpponentVenueAutoLocator`,
`VenueTravelTimeAutofillService`. `lookup()` formate la clé canonique `%.5f` des deux côtés (lecture
et écriture) ; `store()` écrit en `INSERT … ON CONFLICT (club_id, profile, origin_lat, origin_lon,
dest_lat, dest_lon) DO NOTHING` — **jamais d'écrasement**, deux sources qui convergent sur la même
clé fusionnent silencieusement. Le service est optionnel (défaut `null`) pour ne pas casser les
sites de test qui l'omettent ; le conteneur l'autowire en prod.

**Seed one-shot** (migration `Version20260920120000`, avant l'armement RLS — les migrations tournent
sous `amateo_owner`, qui contourne la RLS des tables sources) : rétro-alimente le cache depuis (1)
`opponent_travel.travel_minutes` (siège ACTUEL du club → lieu adverse effectif, override sinon
annuaire) et (2) `place_travel_time` (table d'alors, aujourd'hui `venue_travel_time`) conduite/marche entre deux gymnases, **dans les deux sens** (le
cache est directionnel, la matrice non) — profils `car`/`pedestrian`. Les instructions SQL vivent
dans `Version20260920120000::seedStatements()` (jouée une fois, en production ; elle lit les colonnes
de position de `venue` d'avant le lot 3, puis `place_travel_time`). Le cache reste alimenté par l'autofill de la matrice :
`VenueTravelTimeAutofillCacheTest`.

**Complétude RGPD** : `ErasedClubPurger` (effacement d'un compte → purge par `clubId`,
`FamilyCatalog::purgedWithClub()`), `#[Family(keptAtSeasonPurge: …)]` (club-scoped SANS saison, une purge de
saison ne le touche pas), `RgpdExportService::EXCLUDED_FROM_EXPORT` (donnée d'établissement
RECOMPUTABLE, sans PII — retirée de l'export de portabilité). Détail : `docs/security/rgpd.md` §2.

**P4-249** : un déménagement de siège (`PATCH /api/club/siege`, ci-dessous) purge les anciennes
lignes du cache dont l'origine était l'ancien siège (`ClubTravelCacheRepository::
deleteAllFromOrigin`, tous profils, bornée club) AVANT de relancer le calcul — elles ne sont plus
jamais lues (nouvelle origine = nouvelle clé), elles ne s'accumulent donc plus en base.

### Calcul asynchrone — le calcul quitte le rail synchrone

La rafale IGN pacée à 1/s dépasserait le plafond HTTP prod (`max_execution_time`/
`fastcgi_read_timeout` = 120 s chacun) dès qu'un club a plus d'une poignée d'adversaires ou de
gymnases à router. Le calcul (adversaires ET matrice de gymnases) part donc au **worker**
(`messenger-worker`, patron `GenerateScheduleHandler`) :

- **`App\Message\ComputeTravelTimesMessage`** `{clubId, seasonId, scope}` (`TravelComputeScope`
  `OPPONENTS`|`VENUE_MATRIX`) — dispatché par `POST /api/opponents/travel/resolve`,
  `POST /api/venue-travel-times/autofill`, la passe (c) de `POST /api/opponents/refresh`,
  `PATCH /api/club/siege` quand le siège bouge réellement, et (lot G, 2026-09-30)
  `PUT /api/venues/{id}` quand la position d'un gymnase change RÉELLEMENT (`VenueStateProcessor::
  afterPersist`) — sous DEUX gardes : opt-in (le club a **déjà** ≥1 ligne de matrice pour la saison
  — un simple déplacement ne fait jamais naître une matrice) et verrou non tenu. La position vit sur le
  gymnase de sa saison : le recalcul ne vise que cette saison (`VenueTravelTimeRepository::forSeason`), jamais les
  autres. Les `AUTO` du
  couple impliquant ce gymnase se recalculent (nouvelles coordonnées ⇒ MISS du cache, indexé par
  coordonnées, ⇒ appel IGN) ; les `MANUAL` ne bougent jamais ; les autres couples retombent sur le
  cache. ****Dissociation** (finitions PR D, 2026-10-30) : `PUT /api/venues/{id}` avec `externalRef: ""` stocke la référence FFBB à null, vide adresse et position du gymnase de CETTE saison (les gymnases des autres saisons ne bougent pas, aucun lieu n'est créé), et, s'il reste sans position, VIDE les lignes de matrice du gymnase dans sa saison (saisies manuelles comprises) sans les supprimer, pour que le recalcul reste opt-in ; une valeur fournie dans le même PUT l'emporte (`VenueStateProcessor`). Toast front dédié depuis P4-279 (2026-10-16)** : tant que l'écran Gymnases du wizard
  reste ouvert, il écoute le même flux `club:{id}:travel` (pas d'écoute globale ailleurs dans
  l'app) et toaste « Trajets recalculés. » à la transition terminale — sauf si la matrice
  (`TravelMatrixModal`) est déjà ouverte, qui montre sa propre jauge (`frontend/AGENTS.md`).
  ⚠ **Les trois dispatchers contrôleur (hors le siège) ne dispatchent PAS si un calcul est déjà en
  cours** : `App\Service\TravelComputeLock::isHeld($clubId)` lu
  AVANT le `dispatch` — un second message contre un verrou déjà tenu finirait en
  `RecoverableMessageHandlingException` répétée (voir ci-dessous) sans jamais aboutir. Réponse
  honnête `{queued: false, alreadyRunning: true}` (champ additif OpenAPI) plutôt qu'une mise en
  file qui échouerait en silence ; pour `/opponents/refresh`, seule la passe (c) est concernée —
  (a)/(b) tournent toujours. Le front toaste « Un calcul de trajets est déjà en cours. ».
- **`App\MessageHandler\ComputeTravelTimesHandler`** : pose le GUC tenant lui-même (aucune requête
  HTTP dans le worker → aucun listener pour le faire), acquiert `App\Service\TravelComputeLock`
  (Redis, `SETEX NX` + compare-and-delete par token, patron `MatchPlacementLock`, clé
  `travel_compute:club:{clubId}`) — verrou déjà tenu ⇒ `RecoverableMessageHandlingException` (le
  message repart en file, un seul calcul de trajets à la fois par club). Budget mural
  **~180 s** (`WORKER_BUDGET_SECONDS`), TTL du verrou = budget + 60 s de marge. Un événement
  **terminal est toujours publié**, même sur exception (best-effort : le front doit cesser
  d'attendre), l'erreur elle-même est seulement journalisée.
- **Progression** : `App\Service\TravelProgressPublisher` pousse `{scope, done, total, terminal,
  verdict?}` par paliers de **5** trajets + le terminal, sur le topic Mercure FIXE
  `/clubs/{clubId}/travel` (`docs/security/mercure.md` § async travel-time computation).
- **`travelStatus` servi par `GET /api/opponents/travel`** (par entrée) : `done` (minutes
  présentes) · `pending` (`TravelComputeLock::isHeld($clubId)` — un calcul tourne pour ce club) ·
  `unavailable` (tenté sans résultat, ou pas de lieu à router).
- **`resolve()` ne re-route pas TOUT** — un trajet est une constante : une paire déjà présente au
  cache est sautée. Cibles (`OpponentTravelResolver::pairsToRoute`) = les PAIRES siège→gymnase
  manquantes : (1) un point par lien `OpponentVenueLink` dont le code
  adverse est joué cette saison — le gymnase apparié ; (2) pour un code SANS aucun lien, le point
  VILLE de l'annuaire fédéral (pour que le repli « ville seule » de la projection porte un trajet
  approché) ; dédupliquées par coordonnées arrondies (deux libellés du même gymnase = une paire).
  « Réessayer les manquants » côté écran (`specs/courantes/module-matchs-adversaires.md` § Écran Adversaires)
  est donc littéralement ce même `POST /resolve`.
- **M14 (retours Nico, BCCL 2026-10-27) — la cause du dernier échec, par gymnase.** Un trajet non
  résolu ne dit pas, par lui-même, POURQUOI : `App\Service\Geo\OpponentTravelFailureStore` mémorise
  la carte des causes du DERNIER run (clé d'appariement adversaire → `awaiting_retry`\|`unroutable`)
  dans **Redis** — pas une table, l'information est volatile et n'a de sens que pour le run en
  cours. Clé `opponent_travel_failures:{clubId}:{seasonId}` (même connexion Redis que
  `TravelComputeLock`), `SETEX` TTL **30 jours** (le budget worker/IGN peut rester muet des
  semaines), carte **écrasée en entier** à chaque appel de `OpponentTravelResolver::resolve`
  (`record()` — vide ⇒ `DEL`, jamais un cumul : un code résolu depuis disparaît de la carte).
  `awaiting_retry` = la paire n'a pas été TENTÉE, le budget mural (`budgetExceeded`, § ci-dessus)
  s'est arrêté avant de l'atteindre — une relance reprend. `unroutable` = la paire a été tentée,
  IGN n'a rendu aucune `duration` exploitable (muet / pas d'itinéraire / gymnase mal géolocalisé) —
  une relance seule n'y changera rien tant que la donnée ne bouge pas. **Condition GLOBALE
  (siège non localisé) : aucune cause par ligne** — la carte est effacée (`record($clubId,
  $seasonId, [])`), le bandeau global du front (`useClubGeolocated`) couvre déjà ce cas. Lu par
  `OpponentTravelController::venueView` (`reasonsFor($clubId, $seasonId)`, une fois par requête) et
  servi par ligne sur `GET /api/opponents/travel` (`venues[].travelFailureReason`, `null` si calculé,
  en cours — un calcul en vol n'a pas de « pourquoi » à montrer —, ou jamais tenté) ; le front agrège
  les deux causes et nomme les gymnases concernés dans le bandeau d'échec partiel de l'écran
  Adversaires (`specs/courantes/module-matchs-adversaires.md` § Écran Adversaires). ⚠ **Jamais de
  FLUSHALL** sur cette clé Redis, comme pour tout autre verrou/cache du club — `SET`/`GET`/`DEL`
  ciblés seulement.

### Poser le siège invalide les trajets dérivés (`PATCH /api/club/siege`)

Si l'adresse re-géocodée diverge de plus de ~1 m de l'ancienne (`ClubSiegeController::
coordinatesChanged`, comparaison à 5 décimales — un re-géocodage de la MÊME adresse ne doit rien
invalider), le contrôleur dispatche `ComputeTravelTimesMessage(scope: OPPONENTS)` sur la saison
courante. Le trajet ne vit que dans le cache CONSTANT `club_travel_cache` (directionnel) — un
nouveau siège est simplement une nouvelle clé d'origine, les anciennes lignes ne seraient plus
jamais lues (l'appariement `OpponentVenueLink` lui-même, gymnase apparié compris, ne bouge pas).
**P4-249** : le contrôleur les PURGE explicitement (`ClubTravelCacheRepository::
deleteAllFromOrigin`, avant le dispatch) plutôt que de les laisser mortes en base — cf. ci-dessus.

## 3. L'autofill de la matrice de trajet (`POST /api/venue-travel-times/autofill`)

Le geste qui remplit la matrice `venue_travel_time` (barème voiture + mode NON VÉHICULÉ par couple
de gymnases d'une saison, entité `App\Entity\VenueTravelTime`) sans que l'utilisateur ne
renseigne les paires à la main. ⚠ **Le mode non véhiculé de la matrice est le VÉLO / la
TROTTINETTE** (décision fondateur 2026-09-30, remplace la marche) — la colonne/le champ gardent
leur nom technique `walking*`/`pedestrian` (contrat, entité, cache), seul le SENS change :

1. Le serveur relit **venues + géolocalisations EN BASE** (jamais les valeurs du client) et forme
   les paires non ordonnées de gymnases géolocalisés (`latitude`/`longitude` non nuls sur la ligne `venue` de la saison).
2. **Cap dur : 120 paires** (`VenueTravelTimeAutofillService::MAX_AUTOFILL_PAIRS`) — au-delà, 422
   nommé (`AutofillCapExceededException`), rien n'est appelé côté IGN. Pour 16 gymnases
   (16×15/2=120), c'est la limite ; au-delà, saisie manuelle.
3. Pour chaque paire, chaque mode (voiture/vélo) **déjà `MANUAL`** est SAUTÉ — le cœur de la
   feature : une correction gestionnaire n'est **jamais** écrasée par un re-calcul. Seuls les modes
   `AUTO` ou jamais renseignés partent en requête IGN, sériellement et pacés à 1/s
   (`IgnRoutingClient::travelMinutesBatch`, § ci-dessus). **Le temps à vélo n'est PAS la durée IGN du
   profil `pedestrian`** : `VenueTravelTimeAutofillService::finalizeMinutes` la dérive de la
   **DISTANCE** de cet itinéraire piéton — `ceil(mètres / 250) + 5` (15 km/h + marge fixe de 5 min,
   `BIKE_SPEED_METERS_PER_MINUTE`/`BIKE_MARGIN_MINUTES`) — le profil `car` reste la durée IGN
   directe, inchangé.
4. **Budget mural GLOBAL sur tout le lot** : `IgnRoutingClient::BATCH_BUDGET_SECONDS` = **30 s**
   (`IgnRoutingClient.php`) — sans lui, le cap de 120 paires × 2 profils = jusqu'à 240 appels pacés à
   1/s pouvait tenir la requête ~240 s. Le premier appel part toujours ; à partir du second, une fois
   le budget consommé, les appels suivants ne sont plus dispatchés et leurs clés reviennent dans
   `budgetExceededKeys`. Valeur adossée aux plafonds prod réels : `max_execution_time = 120`
   (couche `zz-prod.ini` de `docker/php/Dockerfile`) et `fastcgi_read_timeout 120s` (`docker/nginx/default.conf`) —
   30 s = le quart, marge pour le dernier appel bloquant + le flush + la sérialisation.
5. Écriture : minute + `source=AUTO`. Une paire dont un mode nécessaire ne résout pas revient
   `unresolved` avec sa raison — `missing_geo` (géo manquante), `routing_failed` (IGN a répondu sans
   durée exploitable ou le transport a échoué) ou **`budget_exceeded`** (le lot s'est arrêté avant
   d'atteindre cette paire — pas un échec, un « relancez pour continuer ») —, **jamais** un échec
   global du lot.
6. Réponse `{filled, unresolved[], skippedManual}`. `OpponentTravelResolver` (trajet adverse, §
   ci-dessous) consomme le même `travelMinutesBatch` et distingue toujours les deux sens de `null`
   (une paire jamais atteinte par le budget vs une clé RÉELLEMENT tentée sans durée IGN) — mais cette
   distinction n'est pas un garde-fou anti-écrasement : `ClubTravelCache` écrit en
   `INSERT … ON CONFLICT DO NOTHING` (jamais un `UPDATE`), et une paire déjà en cache est
   court-circuitée AVANT même d'être routée (cache-first, § ci-dessus) — une relance ne peut donc
   structurellement pas effacer un trajet adverse déjà bon. La distinction reste utile pour un
   `unresolved` honnête (« relancez pour continuer » vs « IGN a vraiment échoué »).

**Route** : management-gated (SEC-07) + saison écrivable (`SeasonAccessGuard::assertWritable` —
archivée → 409) + **rate-limit dédié PAR UTILISATEUR** `venue_travel_time_autofill` (10/h, sliding
window, `config/packages/rate_limiter.yaml`) consommé **après** la résolution du contexte
club/saison (un 400 de contexte ne brûle pas un jeton). **409** si un
autofill concurrent (ou un POST manuel du même couple) a créé la même ligne entre le pré-read et
l'écriture (`UniqueConstraintViolationException` nommée, même idiome rejouable que les autres
contraintes uniques concurrentes).

## 4. Le levier d'intensité (`GET`/`PUT /api/venue_travel_rule_settings/travelTime`)

Le réglage qui décide si la règle implicite `travelTime` (§ ci-dessous) est inactive, une
préférence souple ou une contrainte dure — **une ligne par plan** dans `implicit_rule_setting`
(`App\Entity\ImplicitRuleSetting`, clé de rangement `ImplicitRuleSetting::TRAVEL_KEY` = `travelTime`,
**hors** de l'énumération `ImplicitRuleKey` : aucun des parcours des règles de bien-être ne la voit).
Chaque planning, de saison ou de période, porte la sienne (ADR-0008) ; régler l'une ne touche aucune
autre. Aucune table dédiée.

**Trois réglages** (décision fondateur 2026-09-30, la règle gagne un troisième cran) :

- **`intensity`** — vocabulaire unique `App\Enum\RuleIntensity` (`OFF`/`PREFERRED`/`HARD`), le
  même que les contraintes, les passerelles et le bien-être : `HARD` est rangé tel quel et part au
  moteur en `MANDATORY` (`RuleIntensity::engineValue()`, `ScheduleConstraintBuilder.php:555`) ; l'empreinte d'une version garde le mot du moteur (`:225`).
  `OFF` (« Inactive ») ⇒ la règle **n'est pas émise** au solveur (le
  payload devient byte-identique à un club sans matrice) — la matrice `venue_travel_time`, elle,
  reste **STOCKÉE**, elle n'est simplement pas envoyée.
- **`toleranceMinutes`** (« battement toléré », défaut **20**, bornes 0-60 côté écran) — retranché
  du barème pour l'écart RÉELLEMENT exigé : `max(0, barème − toleranceMinutes)` (`required_gap`,
  `engine/app/solver/constraints/travel.py:146`) — « le club accepte de partir un peu avant la fin
  ou de démarrer un peu après l'heure ».
- **`defaultMinutes`** (défaut **20**, réglable) — le barème d'un couple de gymnases jamais arbitré
  (colonne nulle ou couple absent de la matrice) ; remplace la constante figée d'origine.

Mécanique commune :

- **Identifiant fixe** : `travelKey` **toujours** `travelTime` (le nom de la règle gouvernée) —
  toute autre valeur de chemin rend **404** côté `GET` et `PUT` (le provider et le processor
  vérifient tous les deux `VenueTravelRuleSettingResource::RULE_KEY` : aucun alias silencieux sur
  l'unique réglage le jour où une 2ᵉ clé existera).
- **Le plan** : `?schedulePlanId=` (GET) ou `schedulePlanId` dans le corps (PUT) ; absent :
  refusé 422 « Le planning visé est obligatoire. » (`SoclePlan::PLAN_REQUIRED`) ; le planning de saison se nomme par son identifiant.
- **`GET`** rend la ligne du plan, ou les défauts (`PREFERRED`/20/20, `isDefault` vrai) pour un
  planning de saison sans ligne — `{ruleKey, intensity, toleranceMinutes, defaultMinutes, isDefault}`.
  Lecture ouverte (pas de garde management). Identifiant mal formé : **400** ; plan inconnu, d'un
  autre club ou d'une autre saison que celle de la requête : **404**. Un plan de période sans ligne
  est un cas impossible (la ligne naît avec le plan) : le provider lève, **500**, jamais un repli sur
  la saison.
- **`PUT`** upserte les trois réglages du plan — **management** (SEC-07, avant le 409) ; `intensity`
  hors `OFF`/`PREFERRED`/`HARD` : **422** ; plan inconnu, d'un autre club, d'une autre saison que
  celle de la requête ou identifiant vide : **422 au corps identique** (son existence ne se devine
  pas) ; **409** si la saison de la requête ou celle du plan est archivée.
- **Naissance** : un plan de période reçoit la règle du planning de saison en vigueur, en entier
  (`PlanBirth::copyTravelRule`) ; dans une saison sans plan de saison, `ImplicitRuleSettingRepository::materializeForPlan`
  lui pose la ligne aux défauts. **Une période ne lit jamais la saison** :
  `ScheduleConstraintBuilder::travelRuleOf` lève pour un plan de période sans ligne.
- **Saison suivante** : le planning de saison de la nouvelle saison reprend cran, battement et temps
  par défaut (`SeasonTransitionService::copyImplicitRuleSettings`) ; sans ligne en N, sans ligne en N+1.
- **Version** : la ligne entre dans la copie d'une version (`PlanStates::travelRuleIn`) ; la comparer
  à l'état vivant ignore l'ordre des clés (`PlanState::changesTo`), et un écart s'annonce
  « La règle de trajet change » (`PlanChanges::TRAVEL_RULE`).

## Ce que la matrice + le levier alimentent

- **Le solveur d'ENTRAÎNEMENT la lit** — `POST /generate` seul (jamais `/place-matches`) :
  `ScheduleConstraintBuilder` sérialise la matrice club+saison (TRIÉE) dans le bloc
  `venueTravelTimes` du payload, contrat **`CONTRACT_VERSION`** (`engine/CONTRACT_VERSION`, **1.12**
  à ce jour, repassé en 1.0 pour la v1 puis bumpé 1.0 → 1.1 → 1.2 → 1.3 → 1.4 → 1.5 → 1.6 → 1.7 — l'historique : le bump 2.28→2.29 avait porté notamment ce
  bloc : sens de `walkingMinutes` désormais vélo,
  plus les champs `implicitRules.travelTime.toleranceMinutes`/`defaultMinutes`). Sa présence (≥1
  ligne) — ELLE SEULE — active la règle implicite `travelTime` côté moteur (opt-in au premier
  geste, jamais silencieux : un club sans matrice reçoit un payload byte-identique à avant) ; sauf
  si le levier vaut `OFF`, auquel cas la règle n'est PAS émise malgré la matrice présente.
  L'INTENSITÉ émise est le réglage stocké **?? PREFERRED** (`travelRuleOf`, §
  ci-dessus). Détail du mécanisme moteur (départage « moindre trajet » + battement
  PREFERRED/MANDATORY, barème coach véhiculé/passerelle à vélo, battement toléré retranché, défaut
  20 min) : `engine/docs/constraint-vocabulary.md` §Trajet entre gymnases. Gardé par
  `CrossStack/VenueTravelTimePayloadParityTest`.
- **L'écran** : `TravelMatrixModal` (bouton
  footerExtra « Trajets entre gymnases » de l'étape Gymnases, offert dès ≥2 gymnases) — première
  ouverture (aucune ligne) = consentement passif à l'autofill, **jamais lancé sans clic** ; sinon
  une vraie **matrice N×N**, en LECTURE SEULE (gymnases en lignes ET en colonnes, même ordre,
  diagonale « — », symétrique — A→B = B→A), en-têtes collants au défilement, un filtre texte qui
  restreint les LIGNES (les colonnes restent toutes) ; chaque cellule affiche les deux modes
  empilés (pictogramme voiture/vélo devant chaque valeur), teintés selon l'origine (calculé =
  neutre, saisi à la main = accent + GRAS, légende dédiée) ; une case est un BOUTON qui ouvre une
  modale d'édition à deux champs minutes ; couples non résolus « À saisir » + raison servie ; éditer
  une valeur la passe MANUEL côté serveur, « Recalculer » préserve les MANUEL. Une phrase
  d'explication (lot C) précède la matrice : qui voyage (coach véhiculé/à vélo, passerelle à vélo
  d'office) et où régler le battement toléré. La case **« Véhiculé »** sur la fiche coach
  (`CoachesStep`) choisit le barème appliqué à ses enchaînements. **`TravelRuleNotice`** (encart de
  l'onglet **Bien-être** de l'étape Contraintes, PAS l'onglet Base) — visible seulement si la
  matrice porte ≥1 ligne (même dérivation que `ScheduleConstraintBuilder`) — règle celle du plan affiché (en période, avec le repère « Saison : … ») et offre le sélecteur
  Inactive/Préféré/Obligatoire ainsi que les deux champs `toleranceMinutes`/`defaultMinutes` : la
  copie dit le risque d'Obligatoire (« peut rendre le planning infaisable »), toujours visible même
  en Préféré, pour être lu AVANT de basculer ; désactivé (lecture seule) sur une saison archivée.
  Détail écran complet : `frontend/docs/frontend-wizard.md` §Gymnases/§Coachs/§Contraintes.
- Décisions fondateur détaillées (deux barèmes voiture/vélo, `Coach.isVehicled`, mode non véhiculé
  = vélo (noms techniques `walking*` conservés), battement toléré retranché du barème, cran OFF, le
  trajet jamais dominant) : `etat-des-lieux.md` §2 et §3.

## 5. Contrôle de cohérence de la position d'un gymnase rattaché FFBB (`GET /api/venues/geo-check`)

Motif (étude BCCL 2026-09-30) : un point FFBB faux passe inaperçu et fausse tous les trajets qui en
dépendent — la salle « Annexe » du BCCL (`externalRef` fédéral) portait un point à **1 931 m** de sa
vraie adresse (tombant rue Léon Blum), la BAN ne connaissant par ailleurs pas les numéros 251/253 du
cours Émile Zola en recherche directe. Décision fondateur : pas de carte à repère (P4-131, fermé
2026-09-25, reste fermé) — la fiabilité se couvre par ce contrôle **plus** la saisie manuelle de
coordonnées (§ 1quater).

`App\Service\Geo\VenueGeoCheck::check($clubId, $seasonId)` relit les gymnases du club+saison (le
filtre tenant Doctrine + la RLS scopent déjà, l'appel explicite reste une défense en profondeur) et,
pour chacun portant un `externalRef` (salle FFBB) **et** des coordonnées, compare le point
**ENREGISTRÉ** (jamais un point FFBB frais — l'alerte doit disparaître dès que le gestionnaire
corrige) à l'adresse fédérale de la salle :

1. **`FfbbSalleAddressResolver::resolveAddress`** re-résout l'adresse fédérale (rue + commune)
   derrière le numéro de salle : `searchSallesNearby` autour du point stocké (rayon
   `VERIFY_RADIUS_METERS` = 2000 m, même patron de VÉRIFICATION que
   `FfbbSalleResolver::resolveByExternalRef` (résolution du gymnase fédéral pour la table partagée
   `OpponentVenueSuggestion`, `module-matchs-modele-donnees.md` §1 « Modèle & données transverses ») — frère
   délibérément séparé, celui-ci lit le champ `adresse` que l'autre n'a pas besoin de lire, puis ne
   garde que le hit dont `numero` est **exactement** celui demandé.
2. **(a) `BanGeocodingClient::reverseStreet`** — reverse-géocode le point stocké : si la feature rend
   un type `housenumber`/`street` (jamais `locality`/`municipality`) et que sa rue, normalisée
   (minuscules, accents retirés, numéros de voie et virgules effacés, suffixes bis/ter/quater
   retirés), diffère de la rue de l'adresse FFBB normalisée pareillement →
   **`OTHER_STREET`** (`VenueGeoCheck::sameStreet`/`normalizeStreet`).
3. **(b) sinon**, forward-géocode l'adresse FFBB (`BanGeocodingClient::geocode`) ; si le meilleur
   candidat est un `housenumber` (le numéro EXACT, pas juste la rue) à plus de **300 m**
   (`VenueGeoCheck::FAR_THRESHOLD_METERS`) du point stocké (haversine) → **`FAR_FROM_ADDRESS`**.
4. **Best-effort intégral** : pas d'`externalRef`/coordonnées, salle FFBB introuvable, ou échec réseau
   BAN → aucune alerte pour ce gymnase (jamais une exception, jamais un blocage). **Au plus une**
   alerte par gymnase, (a) prime sur (b).

**Route** `GET /api/venues/geo-check` (`VenueGeoCheckController`, priority 10 — sinon `geo-check`
serait avalé comme un `{id}` par la route item `/api/venues/{id}` d'API Platform, même piège que
`/api/venues/fbi-labels`) : réservé au gestionnaire (déclaration d'accès, contrôle central), club
et saison résolus depuis le contexte courant (jamais un `X-Club-Id` du front). **Lecture seule,
aucune écriture** : le verdict est calculé côté serveur à chaque appel, jamais stocké. Réponse
`list<{venueId, reason: "OTHER_STREET"|"FAR_FROM_ADDRESS", ffbbAddress, pointStreet: string|null,
distanceM: int|null}>` (`OpponentTravelPaths::contribute`, OpenAPI).

**Front** : `useVenueGeoCheck()` (`frontend/src/features/wizard/queries.ts`, `staleTime: Infinity`,
`retry: false`) — invalidé au succès de `useCreateVenue`/`useUpdateVenue`/`useDeleteVenue` (l'alerte
disparaît dès que les coordonnées sont corrigées). Deux affichages du même verdict, jamais recalculé
côté client (`venueGeoAlertMessage`, `frontend/src/features/wizard/lib/venueGeoAlert.ts`) : un
bandeau `NoticeBanner` (tone `warning`) « Position à vérifier » au-dessus du champ géo de la fiche
gymnase sélectionnée, et une pastille `StatusPill` « À vérifier » dans le sélecteur de gymnases —
slot `badge` ajouté à la primitive `Listbox`/`VenueSelect` pour ce besoin (`frontend/docs/
frontend-components.md` §3). Détail écran : `frontend/docs/frontend-wizard.md` §Gymnases.
