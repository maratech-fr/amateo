---
paths:
  - "backend/**"
---

# Backend — conventions & pièges (chargé quand backend/ est touché)

Ce fichier ne remplace pas `backend/AGENTS.md` : référence du domaine, à lire quand on touche le sujet.

- **PHPStan level 8** (extensions Doctrine + Symfony) · **CS-Fixer** `@Symfony` + `@PHP84Migration`
  + risky + Yoda + strict comparisons + `fully_qualified_strict_types` avec `import_symbols`.
- **Rector cible PHP 8.4** (aligné composer `>=8.4`) et son style **fait convention sur `src/` ET
  `tests/`** — notamment `!$x instanceof Foo` plutôt que `null === $x` pour un `?Foo` (P4-24).
  Aucune règle n'est `withSkip`. **Lancer `make -C backend rector` avant tout push backend**
  (dry-run : il montre, il ne fixe pas — le fix : `composer rector` dans le conteneur).
- **Stack Symfony sur la LTS 7.4** (bugs nov. 2028, sécurité nov. 2029) via
  `extra.symfony.require` — Flex filtre TOUS les splits Symfony, transitifs compris.
  ⚠ **Sa seule échappatoire est le LOCK** : un paquet déjà verrouillé en 8.0.x est exempté du
  filtre et n'en sort plus par mise à jour partielle (19 paquets ont vécu ainsi, P4-31).
  **Correctif d'une dérive : `composer update <les paquets>`** — surtout PAS un pin dans
  `composer.json`. Audit : `composer show "symfony/*"` (hors `*-contracts`, `flex`, `mercure`,
  `polyfill-*`) ; gardé par `SymfonyStackAlignmentTest` (lit l'INSTALLÉ, pas le lock).
- **PHPUnit 11** via `vendor/bin/phpunit` — même binaire en CI, `Makefile` et `composer test`.
  Les conteneurs sont en `APP_ENV=dev` par défaut : les tests exigent `-e APP_ENV=test` explicite.
- Piège tests : browser-kit rejoue le cookie JWT d'une requête à l'autre →
  `App\Tests\StartsFreshBrowserSession` là où l'identité change.
- `JWT_COOKIE_SECURE` : `backend/.env` entre dans l'image de prod — le `false` de dev vit dans
  `.env.dev`/`.env.test`, `.env.prod` + `services.yaml` disent `true`
  (gardé par `JwtCookieSecureDefaultTest`).
- **Aucun identifiant interne** (`Pn-x`, `SEC-n`, `ENG-n`, `ADR-n`, `AUD-*`, `DOC-n`, `ALIGN-n`,
  `D-n`, `SAn`…) dans un texte LU par un humain — OpenAPI/`/api/docs` (docblocks de propriété
  SÉRIALISÉS compris), catalogue admin, descriptions/help CLI, messages d'erreur, emails,
  exports. Les COMMENTAIRES de code (`//`, blocs, docblocks NON sérialisés), oui. La substance
  reste, la référence part. Gardé par `PublicTextIsFreeOfInternalIdentifiersTest`.
- 🔴 **Jamais `new ValidationException('chaîne')`** — le 422 serait MUET (liste de violations VIDE, « An error occurred » à l'écran, le message meurt). L'idiome unique : `$this->refuse('…')` (`AbstractStateProcessor`), gardé par `Unit/ValidationExceptionCarriesViolationsTest` qui interdit le constructeur partout ailleurs dans `src/`. Détail et piège d'assertion (`\u0027`) : `backend/docs/error-copy.md` §rail 422.
- 🔴 **Toute lecture de « aujourd'hui » métier passe par `ClockInterface`/`ClubDay`, jamais
  `new DateTime('now')`** — `App\Clock\ClubClock` (`src/Clock/ClubClock.php`) décore le service
  `clock` et est LE seul module qui décide si un club a une horloge simulée active
  (`simulatedTodayFor(Club)`, lu sur `Club::$simulatedToday`) ; un appel direct à l'horloge système
  contourne silencieusement cette capacité pour tout club qui en dépend. Côté front, le même rôle
  est tenu par `shared/lib/clock.ts::todayISO` (jamais `new Date()`), cf. `.claude/rules/frontend.md`.
- 🔴 **Une garde de sécurité dupliquée « en défense en profondeur » sur le MÊME chemin d'écriture peut rendre le NR intestable** — si la garde amont court-circuite le foyer qu'elle double, le test reste vert sans jamais atteindre ce foyer. Falsifier une garde, c'est la désactiver et vérifier le rouge — jamais seulement lire le code. Exemple (`OpponentVenueSuggestionShareTest`) : un filtre contrôleur en ceinture rendait la garde manager intestable, et le payload envoyait une référence qui ne résolvait dans AUCUN des deux cas — vert, les deux gardes désactivées.
- ⚠ **Pièges qui faussent un résultat de test ou de manipulation** (détail du domaine : `backend/AGENTS.md`) :
  - **Pool `cache.schedule`** (payloads solveur, purgé par `CacheInvalidationListener` sur les seuls
    événements Doctrine ORM) : une écriture SQL brute (`dbalExec`, `UPDATE` à la main, `dbal:run-sql`)
    ne l'invalide pas — `bin/console cache:pool:clear cache.schedule` avant une génération qui doit voir le changement.
  - **Base de test avant PHPUnit** : `make db-init-test` une fois, puis `make phpunit`.
  - **Cache figé sous le montage WSL2** : après un pull qui touche `src/ApiResource`/`src/Dto`,
    `bin/console cache:clear` dans php-fpm ; l'opcache est au-dessus (`docker compose restart php-fpm`
    avant `api:openapi:export`) ; le cache de métadonnées API Platform peut survivre à `cache:clear` :
    `rm -rf var/cache/*` dans php-fpm, puis ré-export.
  - **`BaseContext::dbalScalar` (Behat)** rend `''` sur un `SELECT` sans ligne : `''` veut dire « absent »,
    jamais une valeur ; pour vérifier une absence, préférer `COUNT(*)` (toujours une ligne).
  - **État de référence de Behat** (`backend/tests/Behat/ReferenceState.php`, mécanique : `backend/docs/commands.md` § Behat a sa base) :
    une propriété statique d'un trait est propre à chaque classe qui l'utilise — ce qui doit
    survivre d'un scénario à l'autre vit dans `ReferenceState::shared()`, pas dans le trait ;
    `buildSmallClub()` est la PREMIÈRE écriture de son scénario (il peut restaurer la base : tout ce
    qui précède est perdu) ; jamais de jeton gardé en mémoire (la restauration défait la session,
    il est reforgé par `mintToken`) ; tout DDL de base passe par les quatre fabriques de
    `ReferenceState` (liste fermée de cinq noms), jamais par un SQL écrit à la main ; la
    restauration coupe les connexions à `amateo_behat` (worker compris : `doctrine_ping_connection`).
  - **`messenger-worker` garde le code chargé à son démarrage** (sortie par `--time-limit=3600` ou
    `cache:clear`, `restart: unless-stopped` le relance) : après un changement de handler/service de la
    génération async, `docker compose restart messenger-worker`. `restart php-fpm` change son IP et
    `nginx` garde l'ancienne (`upstream php_fpm`) : 502 sur `/api/*` — toute séquence de restart
    backend finit par `nginx`, EN DERNIER.
