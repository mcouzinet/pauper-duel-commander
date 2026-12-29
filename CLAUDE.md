# PDC - Pauper Duel Commander

## Projet
Site web pour le format Magic: The Gathering "Pauper Duel Commander" (PDC).
Gestion de règles, ban list, tournois, decklists, et validateur de deck.

Tout vit dans `site/`. La racine ne contient que la documentation, plus
`deploy-staging.sh` (prévisualisation d'une branche sur Surge, cf. `DEPLOY.md`).

## Stack Technique
- **Framework**: Astro 7 (Node 22.23.4 ou plus ; la CI est en 24), `output: 'static'` (aucun adaptateur, aucun SSR)
- **CSS**: Tailwind CSS 4 via `@tailwindcss/vite` — config CSS-first, pas de `tailwind.config.js`
- **Polices**: auto-hébergées (`site/public/fonts/`) — aucun CDN tiers
- **JS**: TypeScript vanilla, aucun framework UI
- **Contenu**: JSON dans `site/content/` (content collections Astro)
- **API**: PHP 8 standalone, sans framework : quatre points d'entrée (validateur, deux formulaires, connexion du CMS)
- **Tests**: PHPUnit 9 (API)
- **API externe**: Scryfall (données cartes Magic)

Le site est entièrement pré-rendu. Le validateur de deck est **la seule chose
qui s'exécute à l'exécution** : la prod n'a besoin que de PHP, pas de Node.

> Historique : le site tournait sous WordPress (Bedrock + Timber + ACF Pro +
> Polylang). Cette stack a été supprimée ; l'historique git en garde la trace.
> La spec de migration a été retirée : elle décrivait une cible qui avait
> divergé de ce qui a été implémenté. Le code fait foi.

## Structure du Projet
```
Dockerfile, docker/              # image du VPS : build Astro puis Apache + PHP 8.3
.github/workflows/deploy.yml     # rebuild hebdo / manuel (webhook Dokploy) + contrôle de la prod
.github/workflows/ci.yml         # « build & test », requis pour merger (decklists modifiées validées)
.github/workflows/cms-auto-merge.yml # PR cms/... : garde-fou site/content/, auto-merge ; conflits quotidiens
docs/cms-comite.md, docs/guide-comite.md # architecture du CMS ; guide des membres du comité
site/
├── astro.config.ts              # static, trailingSlash always, site, sitemap, Tailwind
├── content/                     # SOURCE DE VÉRITÉ du contenu
│   ├── banlist.json             # bannedAsCommander / bannedInDeck (cards calculé au build)
│   ├── banlist-history/*.json   # une annonce officielle par fichier (collection)
│   ├── decklists/*.json         # decklist MTGO dans un champ texte
│   ├── matches/*.json           # appariements par tournoi (pas encore affichés)
│   ├── rules/{fr,en,it}.json    # règlement et FAQ (lib/rules.ts : repli it -> en par fichier)
│   └── tournaments/*.json       # top8, metaList, participants
├── public/
│   ├── .htaccess                # Redirections 301 des anciennes URLs WordPress
│   ├── robots.txt, favicon.ico
│   ├── admin/                   # CMS du comité (Sveltia) : index.html, config.yml, .htaccess
│   ├── api/                     # API PHP, déployée telle quelle
│   │   ├── validate-deck.php    # Validation d'un deck (public)
│   │   ├── submit-decklist.php  # Soumission decklist -> PR (public modéré)
│   │   ├── submit-tournament.php # Soumission tournoi -> PR (organisateurs)
│   │   ├── cms-auth.php         # Connexion GitHub du CMS (/admin)
│   │   ├── .htaccess            # N'autorise que ces quatre points d'entrée
│   │   ├── lib/
│   │   │   ├── config.php       # Constantes, CORS, secrets, autoload
│   │   │   ├── CmsAuth.php      # Échange OAuth GitHub pour Sveltia
│   │   │   ├── DeckValidator.php    # Les 9 règles PDC
│   │   │   ├── DecklistParser.php   # Texte MTGO -> tableau
│   │   │   ├── ScryfallService.php  # Client Scryfall + cache fichier
│   │   │   ├── RateLimiter.php      # Fenêtre fixe, état fichier
│   │   │   ├── GitHubClient.php     # Branche + commit multi-fichiers + PR
│   │   │   ├── TurnstileVerifier.php    # Captcha, fail-closed
│   │   │   ├── DecklistSubmission.php   # Input -> JSON collection decklists
│   │   │   ├── DecklistSubmissionController.php
│   │   │   ├── TournamentSubmission.php # Input -> JSON tournoi + decklists top 8
│   │   │   └── TournamentSubmissionController.php
│   │   ├── data/                # banlist.json généré au build (gitignored)
│   │   └── cache/               # Cache Scryfall + rate limit (gitignored)
│   ├── video/                   # Vidéo d'accueil fr/en, réencodée (scripts/encode-video.sh)
│   └── img/ fonts/
├── src/
│   ├── content.config.ts        # Schémas zod : tournaments, decklists, banlistHistory
│   ├── pages/{fr,en,it}/        # Routes MINCES (slugs localisés) -> composant partagé
│   ├── pages/404.astro
│   ├── layouts/Base.astro       # Seul layout
│   ├── components/pages/        # Une page = un composant partagé, prop `locale`
│   ├── components/              # BanListGrid, CardList, ManaCurve, Top8, MetaMosaic, CommanderTable, GuildGrid...
│   ├── lib/                     # scryfall.ts, deck-renderer.ts, i18n.ts, routes.ts...
│   ├── i18n/{fr,en,it}.json
│   ├── scripts/                 # JS client (mobile-menu, card-preview, analytics, decklist-detail)
│   └── styles/globals.css       # @theme Tailwind 4 + classes composites
├── promo/reel/                  # Sources de la vidéo de présentation (cf. plus bas)
├── scripts/
│   ├── copy-banlist.mjs         # content/banlist.json -> public/api/data/ (+ cards = union)
│   ├── copy-admin.mjs           # node_modules/@sveltia/cms -> public/admin/ (sans .map)
│   ├── check-cms-config.mjs     # CI : config.yml déclare toutes les clés du contenu
│   ├── check-jsonld.mjs         # CI : aucun bloc JSON-LD de dist/ ne contient « </ »
│   ├── warm-scryfall-cache.mjs  # pré-remplit le cache Scryfall avant le build
│   ├── check-commander-names.mjs # audit des généraux des tournois (nom exact, peu commune)
│   ├── subset-mana-font.mjs     # réduit la police mana aux glyphes utilisés (à la main)
│   ├── smoke-check.sh           # vérifie la prod après déploiement (CI)
│   └── encode-video.sh          # master vidéo -> public/video + poster
└── tests/                       # PHPUnit + fixtures Scryfall
```

## Commandes
```bash
cd site
npm run dev       # Dev (copie la ban list + réchauffe le cache Scryfall au préalable)
npm run build     # Build -> site/dist/  (même prélude que dev)
npm run check     # astro check : propre (0 erreur, 0 avertissement, 2 hints)
npm test          # PHPUnit (API)
```

`npm run dev` ne sert pas le PHP. Pour tester le validateur en local, lancer
`php -S 127.0.0.1:8000` depuis `site/public/`.

**Déploiement** : VPS Tolarian (Dokploy), qui construit le `Dockerfile` à chaque
push sur `main` ; les tests tournent sur la PR. `gh workflow run deploy.yml`
relance un build. Détails dans `DEPLOY.md`.

## Contenu

Les JSON de `site/content/` sont édités à la main. Schémas dans
`src/content.config.ts` (zod) — toute modification de forme doit y être répercutée.

Le CMS du comité (`/admin`, Sveltia CMS, cf. `docs/cms-comite.md`) édite ces
mêmes JSON. **Toute modification de `content.config.ts` est répercutée dans
`public/admin/config.yml`** (champ, facultatif, énumération), et inversement :
le CMS réécrit un fichier entier avec les seuls champs qu'il connaît, un champ
oublié disparaît au premier enregistrement. `scripts/check-cms-config.mjs` (CI)
vérifie que chaque clé du contenu est déclarée, et qu'une clé laissée vide
quelque part n'y est pas obligatoire. Correspondance : zod obligatoire sans
défaut = `required: true` ; `.optional()`, `.nullable()`, `.default()` =
`required: false`. Le CMS **omet** un champ facultatif vide
(`omit_empty_optional_fields`) : une chaîne que le contenu laisse parfois vide
porte donc `.default('')` côté zod (`city`, `playerName`, `score`), et
`decklistSlug` `.default(null)`, sinon le build casse. Les JSON sont indentés à
4 espaces (`output.json`), comme le CMS les écrit. `matches/` n'est pas dans le
CMS.

`banlist.json` a deux listes d'affichage (`bannedAsCommander`, `bannedInDeck`).
`cards`, leur **union**, seule lue par le validateur, n'est **plus écrite à la
main** : `scripts/copy-banlist.mjs` la calcule (triée, dédoublonnée) dans
`public/api/data/banlist.json`, et `getBanlist()` fait le même calcul côté pages.
Ne pas remettre de clé `cards` dans la source (`BanListTest` le refuse). `lastUpdated` et
`content/banlist-history/` alimentent la date affichée et le badge « Nouveau ».

Les decklists acceptent un champ `tags` (éditorial). Seule valeur reconnue
aujourd'hui : `"debutant"`, qui place la liste dans le rayon « Pour commencer »
de l'index. C'est un choix humain, à revoir quand la collection grossit.

**Ne jamais lire `content/banlist.json` directement depuis une page** : passer par
`lib/banlist.ts`. C'était copié dans cinq pages, chacune reconstruisant son propre
Set.

`banlist-history/` est une collection (un fichier par annonce) affichée en
historique sur la page ban list. Modèle : `date`, `source`, `kind`
(`initial`|`update`), `changes[]` (`card`, `type` = `banned`|`unbanned`|`restricted`,
`experimental?`), `notes[]` (`{fr, en, it?}`, facultatif). C'est de l'affichage :
mettre à jour `banlist.json` reste nécessaire pour que le validateur en tienne
compte.

Dans `notes[]`, `fr` et `en` sont obligatoires (ce que publie le comité) ; les
langues ajoutées ensuite sont facultatives et replient sur l'anglais via
`noteText()`, pour qu'une annonce puisse partir avant d'être traduite partout.

Noms de cartes : toujours l'orthographe canonique Scryfall (ban list,
`metaList`, historique) — le validateur compare des noms.

Le champ `details` d'un tournoi est une chaîne **unique, non localisée**, et
c'est **délibéré** : le texte de l'organisateur (horaires, PAF, lots) reste en
français dans les trois langues. Ne pas le passer en `{fr, en, it}` — cela
obligerait chaque organisateur à écrire trois versions de son annonce.

Un tournoi peut porter la suite de son classement final dans `standings`
(facultatif) : les places après le top 8, même forme que `top8` (`decklistSlug`
facultatif), affichées repliées sous le top 8. Un bilan compte tous les matchs joués, phase
finale comprise (une finale à 1-1 est un nul). Une decklist liée depuis
`standings` porte son résultat comme celles du top 8 (`resultsBySlug`). C'est de
l'affichage : la méta lit toujours `metaList`, qui doit compter les mêmes
généraux. Une place inconnue s'écrit `???`, comme ailleurs.

`content/matches/<tournoi>.json` garde les appariements ronde par ronde
(`matches`, schéma dans `content.config.ts`), pour une future matrice des
matchups : rien ne les affiche encore, trop peu de données. Un joueur y est sa
place finale, qui donne son général ; une exemption, ou un adversaire absent,
compte comme une victoire. Retoucher le classement d'un tournoi (une place qui
saute) oblige à renuméroter son fichier de matchs. Les bilans qu'on en déduit,
phase finale comprise, doivent être ceux du classement.

## CMS du comité

Les membres du comité (collaborateurs **Write**) éditent le contenu dans
`/admin` (Sveltia CMS), sans relecture : **enregistrer publie**. Comme `main`
est protégée sans bypass, rien n'y est commité directement : chaque
enregistrement ouvre une PR `cms/<collection>/<slug>`, et
`cms-auto-merge.yml` l'étiquette `cms`, la marque prête et arme l'auto-merge
squash ; GitHub merge quand « build & test » est vert. Décision et détails :
`docs/cms-comite.md` ; mise en service : `DEPLOY.md` ; guide des membres :
`docs/guide-comite.md` (à tenir à jour quand le modèle de contenu change).

- **`ci.yml` est le seul filet** : ce qu'il ne contrôle pas sur une PR `cms/...`
  part en ligne. Une decklist ajoutée ou modifiée y passe le validateur PDC
  (réseau Scryfall, fail-closed). Ne pas rendre une de ses étapes facultative
  sans mesurer cela.
- **Garde-fou** : l'auto-merge n'est armé que si toute la PR est sous
  `site/content/`, et il est désarmé (avec commentaire) dès qu'un commit sort de
  ce dossier. Filet contre l'erreur, pas barrière de sécurité (le workflow d'une
  PR est celui de sa branche).
- Un échec se voit en français : commentaire d'échec dans `ci.yml`, conflit
  signalé chaque jour par `cms-auto-merge.yml`. Ces messages s'adressent au
  comité, pas au mainteneur.
- Réglages vérifiés par `check-cms-config.mjs` : `publish_mode` `preview`,
  `allow_incomplete_drafts: false`, pas de `direct_publish`, `auth_endpoint`
  `api/cms-auth.php`, `squash_merges`, messages de commit « Contenu : ... ».
- Les secrets du déploiement vivent dans l'environnement GitHub `production`
  (restreint à `main`), jamais au niveau du dépôt : un membre Write peut pousser
  un workflow.
- Le merge par l'auto-merge ne déclenche pas `deploy.yml` (règle GitHub sur
  `GITHUB_TOKEN`) : Dokploy reconstruit quand même, le contrôle de prod attend
  le lundi.

## API / Validateur

`POST /api/validate-deck.php` — `commander`, `partner` (optionnel), `decklist`,
`locale` (optionnel : `fr` par défaut, `en` et `it` acceptés ; toute autre valeur
retombe sur `fr`).
Réponse : `{success, data: {is_valid, errors[], warnings[], stats{}}}`.

Les 9 règles sont documentées en tête de `DeckValidator.php`.

### Soumissions (formulaire -> PR GitHub)

Deux endpoints ouvrent une PR que quelqu'un relit avant merge ; le merge déclenche
le déploiement. Ils partagent Turnstile (fail-closed), un honeypot, le quota
5/h/IP et `GitHubClient` (commit multi-fichiers via l'API Git Trees).

Chaque PR est étiquetée (`PDC_LABEL_DECKLIST` / `PDC_LABEL_TOURNAMENT`), pour
distinguer les deux sortes sans les ouvrir. La labellisation est un **second
appel** (GitHub ne prend pas de label à la création d'une PR) et elle est
**best-effort** : si elle échoue, `GitHubClient::label()` avale l'erreur et la
soumission reste un succès. Échouer ici signalerait une erreur pour une PR qui
existe, et le soumissionnaire renverrait tout — une PR sans label est un défaut
cosmétique, un doublon non.

`POST /api/submit-decklist.php` — form-encodé. Un deck illégal est refusé (422),
sans PR.

`POST /api/submit-tournament.php` — **JSON** (`top8` est imbriqué) : `accessCode`,
`title`, `date`, `location?`, `city?`, `participants?`, `top8[]`, `meta?`,
`locale?`. Une seule PR contient le tournoi **et** les decklists légales du top 8,
`decklistSlug` câblé entre les deux.
Réponse : `{success, pr_url, included[], rejected[]}`.

Les secrets (`GITHUB_TOKEN`, `TURNSTILE_SECRET`, `ORGANIZER_CODE`) sont des
variables d'environnement Dokploy préfixées `PDC_`, lues par `pdc_secret()` ;
absents, l'endpoint répond **503**. Mise en place : `DEPLOY.md`.

### Connexion du CMS

`/api/cms-auth.php` (logique dans `CmsAuth`) : le CMS du comité ne peut pas
échanger un code OAuth dans le navigateur, il faut le secret client de la
GitHub App. Portage PHP de `sveltia-cms-auth` (cf. `docs/cms-comite.md`, 4) :
`GET` redirige vers GitHub avec un `state` en cookie, le rappel (`code`)
compare le `state` (400 sinon) et remet le jeton à `/admin` par `postMessage`,
`POST` JSON relaie le rafraîchissement. Secrets `PDC_CMS_GITHUB_CLIENT_ID`,
`PDC_CMS_GITHUB_CLIENT_SECRET` (503 sans eux), origine
`PDC_CMS_ALLOWED_ORIGIN` (défaut la prod). Rien n'est stocké. Le jeton n'est
posté qu'à l'origine autorisée, **jamais à `'*'`** ; aucun en-tête CORS (même
origine que `/admin`), un `Origin` étranger est refusé (403). Quota propre,
30/min/IP.

### Invariants à ne pas casser

- **La ban list n'est jamais optionnelle.** Si elle ne peut pas être chargée,
  `get_banned_card_names()` lève une `RuntimeException` et l'endpoint renvoie
  **503**. Ne jamais revenir à "avertir et continuer" : cela validerait des decks
  contenant des cartes bannies (c'était le bug corrigé).
- **Éligibilité du général (règle 2.4)** : Créature, Véhicule, Vaisseau Spatial ou
  Background (`COMMANDER_TYPES`), ayant été imprimé **au moins une fois** en peu
  commune. La rareté se juge sur **toutes** les impressions papier/MTGO
  (`get_all_rarities`, via `prints_search_uri`), **Arena exclu** — pas sur la seule
  impression par défaut de Scryfall. Ne pas retomber sur `$card->rarity` seul
  (bug : Baleful Strix, rare par défaut mais commandant légal, était rejeté).
- **`api/data/banlist.json` est le seul chemin.** C'est le seul qui résout
  à l'identique dans le dépôt, dans `dist/` et en production, parce que `api/`
  est ce qui est réellement déployé. `content/` n'est pas déployé, et sa ban list
  n'a plus de `cards` : il n'y a plus de repli dessus. Un checkout jamais
  construit répond 503 (`npm test` et `npm run build` génèrent le fichier).
- **Garde-fous d'abus** : 20 req/min/IP (429), 120 cartes distinctes max (422),
  20 lookups Scryfall de secours max par requête, 50 Ko max (413). Le coût réel
  n'est pas la taille du corps mais les noms inconnus : chacun déclenche une
  requête Scryfall isolée avec 100 ms d'attente.
- **Une carte écrite sur plusieurs lignes est une seule entrée** :
  `DecklistParser::parse()` additionne ses quantités. Une entrée par ligne
  laissait « 1 Sacred Peaks » deux fois passer la règle 6, qui lit la quantité
  de chaque entrée.
- **Le parseur accepte les exports des deckbuilders** (Moxfield, Archidekt,
  Arena, TappedOut, Deckstats) : édition et numéro, foil, tags et en-têtes de
  section sont retirés, la maybeboard et les jetons ignorés, et un exemplaire du
  général présent dans la liste est retiré (`without_commanders`). Une
  soumission est enregistrée en lignes « quantité nom » (`to_text`), jamais en
  texte brut : sinon la page publiée afficherait « (2X2) 117 » comme une carte.
- **`X-Forwarded-For` est ignoré volontairement** dans `RateLimiter::client_id()`
  (falsifiable). Le lire nécessiterait une allow-list de proxys de confiance.
- **Seuls les quatre points d'entrée sont joignables** (`validate-deck`,
  `submit-decklist`, `submit-tournament`, `cms-auth`). Le quatrième est la
  connexion GitHub du CMS du comité, seul moyen d'y garder le secret client. `lib/`, `cache/` et `data/` sont
  refusés par `.htaccess` (Apache) — équivalent nginx en commentaire dedans.
- **Le formulaire tournoi publie des résultats, pas des annonces.** Une date
  future est refusée (422 `date_future`) : `TournamentDetailPage` masque tout le
  bloc résultats tant que la date n'est pas passée, donc une telle soumission
  publierait une page vide de ce que l'organisateur a saisi.
- **Une decklist illégale n'annule pas le tournoi.** Elle est écartée de la PR et
  sa place garde `decklistSlug: null` (l'état normal de la collection) ; le motif
  part dans la réponse et dans le corps de la PR. Ce qui reste invariant : une
  liste illégale ne devient jamais du contenu publié. Ne pas basculer vers « tout
  rejeter » — un tournoi est un fait, il ne doit pas dépendre d'une faute de
  frappe sur l'une des huit listes.
- **Le code organisateur est vérifié APRÈS Turnstile.** L'ordre inverse serait
  moins cher mais laisserait un bot force-brute le code sans résoudre de captcha.
- **Budget de validation** (`PDC_SUBMIT_VALIDATION_BUDGET`, 20 s) : valider huit
  decks peut dépasser le `max_execution_time` d'un mutualisé. Au-delà du budget
  les listes restantes sont marquées « non vérifiées » et écartées — jamais
  publiées sans contrôle.
- **Les erreurs de forme sont des codes, pas de la prose** (`title_required`,
  `date_future`…). Le message traverse le réseau et est traduit côté navigateur
  (`submitTournament.js.formErrors`) : y écrire une phrase française la ferait
  lire à toutes les langues.

## Vidéo de présentation

La page d'accueil lit `public/video/pauper-duel-commander-{fr,en}.mp4`
(l'italien reprend l'anglaise), avec la miniature en poster. Ce sont des copies
réencodées, pas des sources :

1. `promo/reel/reel.html` est le montage : une fonction **pure** du temps, sans
   animation CSS ni horloge. `sfx.js` synthétise effets et musique sur la même
   ligne de temps. Depuis `promo/reel/`, `node render.cjs` capture l'image à
   60 i/s avec Puppeteer et produit le master 1080p dans `out/` (gitignored, ~8 min).
   `--en` pour la version anglaise, `stills 12.4 30` pour vérifier quelques
   images, `thumbnail` pour la miniature YouTube 1280x720 (`thumbnail.html`).
2. `scripts/encode-video.sh <master> <nom> [miniature]` en tire la version du
   site (30 i/s, CRF 25, `+faststart`) et le poster.

À tenir en modifiant le montage :
- **Rien de daté.** Aucun nombre de tournois, de généraux ou de decklists,
  aucune date d'annonce : la vidéo doit durer. Les seuls nombres sont ceux des règles.
- **Aucun général à la mode en vedette** : un général qui domine peut être banni.
  L'exemple est Garland, et les cartes montrées avec lui sortent de sa decklist
  d'Artefacts #7.
- Rien de banni à l'écran hors de la scène de la ban list : le défilé des
  généraux (`ROLL`) et le mur de cartes en fond (`WALL_BANNED`) sont à revoir à
  chaque annonce du comité.
- Le mur de cartes défile sans jamais boucler (assez de rangées pour toute la
  vidéo) : bouclé, il sautait d'une rangée toutes les 7,7 s, ses rangées étant
  des cartes différentes.
- Chaque scène commence sur un temps de la musique (120 BPM, `B(n)`) et ses
  horaires internes sont relatifs à son début : allonger une scène, c'est déplacer
  une borne de `R` ou `W`.
- Le français est écrit dans le balisage ; l'anglais est la table `EN` (sélecteur
  -> HTML), qui reprend les formulations de `src/i18n/en.json`.
- Les images de cartes viennent de Scryfall (URL épinglées, impression dans la
  rareté qui rend la carte légale là où elle est montrée) : le rendu a besoin du
  réseau. Les chemins de Puppeteer et de Chrome for Testing dans `render.cjs`
  sont ceux de la machine qui a produit la vidéo.

## Conventions de Code

### PHP
- Classes `PascalCase`, méthodes `snake_case` statiques
- Constantes définies avec un garde `if (!defined(...))` pour que les tests
  puissent les surcharger
- Chaque classe refuse d'être appelée directement (garde `basename()`)
- Messages d'erreur utilisateur dans `DeckValidator::MESSAGES` (fr + en + it),
  sans accents côté français — l'italien garde les siens, les retirer y ferait
  des fautes (`rarità`, pas `rarita`). Ne pas écrire de littéral dans un message :
  passer par `self::msg('id', ...)`, sinon les autres langues reparleront
  français. Un test vérifie que chaque id porte bien les trois langues.

### Tests
- **Hermétiques, jamais de réseau.** `ScryfallService` lit à travers un cache
  fichier ; `tests/bootstrap.php` le pré-remplit avec de vraies réponses Scryfall
  de `tests/fixtures/scryfall/`. Toute carte utilisée dans un test doit y avoir
  sa fixture, sinon le test tape l'API réelle.
- Les fixtures sont choisies pour isoler une règle à la fois.
- La suite lit une ban list figée (`tests/fixtures/banlist.json`), pas
  `content/banlist.json` : une annonce du comité ne doit casser aucun test (la
  légalisation de Bastion Protector, banni d'exemple, l'a fait). Seul
  `BanListTest` charge la vraie, sans y chercher de carte précise.
- Nouvelle fixture : `curl -A "PDC-Test/1.0" --get "https://api.scryfall.com/cards/named"
  --data-urlencode "exact=Nom" -o tests/fixtures/scryfall/name_<slug>.json`
  (slug = minuscules, non-alphanumériques -> `-`, cf. `pdc_sanitize_key`)

### Astro / TypeScript
- **Une page = un composant partagé** dans `src/components/pages/`, avec une prop
  `locale`. Les fichiers sous `src/pages/{fr,en,it}/` sont des **routes minces**
  qui importent ce composant et fixent `locale` (les pages `[slug]` y gardent leur
  `getStaticPaths`). Ne pas dupliquer une page par langue.
- Slugs localisés dans `src/lib/routes.ts` (table unique) : `route()` et
  `translatePath()`. Le sélecteur de langue s'en sert — ne pas faire de
  remplacement `/fr/` -> `/en/` à la main (ça 404 sur les segments traduits).
- Traductions via `t(key, locale)` de `src/lib/i18n.ts`. Repli **sur l'anglais**,
  puis sur le français : `it → en → fr`, `en → fr`. Une clé absente partout
  s'affiche brute (son nom), jamais vide.
- Ajouter une clé dans `fr.json`, `en.json` **et** `it.json` — les trois
  catalogues ont la même forme
- Ne pas écrire de littéral dans un composant en testant la langue
  (`locale === 'fr' ? … : …`) : c'est invisible pour toute langue ajoutée ensuite.
  Les titres et descriptions SEO vivent en `<namespace>.seoTitle` /
  `.seoDescription`. Les composants qui parcourent une branche entière du
  catalogue passent par `messagesFor(locale)`, jamais par un import direct du JSON.
- Un script client ne peut pas appeler `t()` : il lit `document.documentElement.lang`
  et se sert d'une table locale (cf. `card-preview.ts`)
- Construire les URL avec `route()` de `lib/routes.ts`, jamais par interpolation :
  c'est une URL en dur qui avait mis les 15 liens « Deck » des top 8 en 404
- Une nouvelle page = un composant dans `components/pages/`, monté par deux
  routes minces (`pages/fr/…` et `pages/en/…`)
- Un script client `is:inline` ne voit pas les variables Astro : passer les
  valeurs par des `data-*` attributs (cf. bouton d'export de decklist)
- Page decklist : chaque carte est rendue **une seule fois** (`CardList`), en
  ligne qui sert aussi de déclencheur d'aperçu. Regrouper, trier, filtrer par
  coût et la vue Visuel travaillent sur ces mêmes lignes et leurs `data-*`
  (`scripts/decklist-detail.ts`) : ne pas dupliquer la liste par mode. Les
  images de la vue Visuel sont `loading="lazy"` dans une boîte non affichée ;
  c'est ce qui évite à la vue Liste de télécharger 99 images, ne pas l'enlever.
  Les libellés du script viennent d'un bloc JSON construit avec `t()`.
- Les styles d'une page dans un fichier à part (`decklist.css`) vont dans
  `@layer components` : hors couche, ils battraient les utilitaires Tailwind
  (`lg:hidden` restait sans effet).
- Le top 8 d'un tournoi est un podium (`Top8`) : les trois premiers en cartes,
  dans l'ordre des places dans le balisage et dessinés 2-1-3 par CSS, puis les
  places suivantes en lignes compactes (`Standings`, les mêmes lignes servent au
  reste du classement), à côté du podium quand l'écran le permet. Pas de
  mosaïque ici : un top 8 est un classement, pas une part.
- Une paire (partenaires, général et background) montre ses deux cartes partout :
  en éventail sur le podium, deux vignettes superposées dans les lignes et le
  tableau (`pair-thumb`, seule la principale déclenche l'aperçu), une tuile
  coupée en deux dans la mosaïque. `CommanderStat` et `Top8Entry` portent
  `partnerImage` / `partnerCardImage`. Styles dans `results.css` : un élément dont ces
  règles fixent la mise en page n'en reçoit pas d'un utilitaire `flex`/`grid`,
  qui l'emporterait.
- Page méta : la mosaïque (`MetaMosaic`, treemap de `lib/treemap.ts`, contrôle
  `node scripts/check-treemap.mjs`) donne à chaque général une surface égale à
  sa part ; la traîne remplit la dernière case de petites vignettes. Les entrées
  sans général (`???`) ont leur propre case : fondues dans la traîne, elles
  s'affichaient « 0 autres généraux » quand il n'y en avait pas. Chaque tuile
  est un conteneur de taille : ses libellés apparaissent selon la place
  (requêtes `@container` dans `results.css`, tailles de police hors utilitaires).
  Identités en grille des guildes (`GuildGrid`), couleurs en colonnes
  (`ColorColumns`), chiffres exacts dans `CommanderTable`.
- Page méta, « Masquer les généraux bannis » : chaque classement existe en deux
  exemplaires pré-rendus (`withoutBanned`), sans bannis dans le dénominateur non
  plus. Le treemap et les parts dépendent du champ : masquer des lignes côté
  navigateur les laisserait faux.
- Page d'un tournoi : son plateau suit le même schéma (mosaïque, tableau, guildes,
  couleurs) ; la meilleure place de chaque général au top 8 est marquée sur sa
  tuile (`places`, clé sur le nom complet et sur la carte principale, car un top 8
  peut écrire une paire sans son partenaire).
- Une barre de part (`share-bar`) mesure sa part sur 100 %, jamais par rapport au
  plus grand de sa liste, et se lit à côté de son nombre imprimé. Avec une échelle
  par graphique, 6 % dessinait une barre pleine à côté d'une couleur à 51 % en
  demi-barre. Le classement des généraux n'a pas de barre : à quelques %, elle
  n'aurait été qu'un trait.
- Audience : Umami auto-hébergé (`umami.tolarianstudio.com`, script dans
  `Base.astro`), sans cookie, donc sans bandeau de consentement. Il ne compte que
  le domaine de prod (`data-domains`). Un événement se déclare dans le balisage
  (`data-analytics="nom"` + `data-analytics-*`) et part par `track()` de
  `scripts/analytics.ts` : jamais d'appel direct à `umami`.
- JSON-LD : toujours passer par `jsonLd()` de `Base.astro` (prop `schemas`),
  qui échappe `<` en `\u003c`. Un `JSON.stringify` brut dans `set:html` laisse
  un titre contenant `</script>` fermer la balise. `scripts/check-jsonld.mjs`
  (CI) échoue sur tout bloc de `dist/` qui contient `</` ou n'est pas du JSON.
- Un contrôle qui ne marche qu'avec JavaScript porte `data-needs-js` : il est
  masqué sans JS (`globals.css`, la classe `js` est posée dans `Base.astro`).

### CSS
- Tailwind 4 : tokens dans `@theme {}` de `globals.css`, pas de fichier de config
- Mobile-first ; classes composites (`magic-card`, `btn-primary`, `page-head`,
  `panel`, `deck-card`, `badge`, `stat-pill`, `quick-tile`) en `@apply`
- `magic-card` (bordure orange) est réservée aux objets cliquables ; utiliser
  `panel` pour un simple conteneur, sinon l'orange perd sa fonction d'accent
- Une couleur lue par `var()` dans un style en ligne (barres de `DeckColors`,
  colonnes de `ColorColumns`) doit vivre dans `@theme static` : Tailwind n'émet
  que les variables qu'une classe utilise, et sans `static` ces barres
  s'affichaient sans couleur
- Pas de virgule entre deux conditions d'un `@container` : la minification du
  build (Lightning CSS) supprime la règle en silence. Écrire `or`.
- Titres en blanc (`text-text-primary`), jamais de grand titre en orange :
  `text-magic-gradient` ne sert plus qu'à « Commander » dans le titre d'accueil,
  qui reprend le logo
- `--color-text-muted` est le plancher de contraste (4,9:1) : ne pas le diluer
  avec une opacité
- Texte sur un aplat orange : `text-bg-primary` (6,1:1), jamais blanc (3,16:1,
  sous AA). Même principe que les badges pleins

## Points d'Attention
- `site/dist/`, `site/public/api/{data,cache}/` et `public/api/data/banlist.json`
  sont générés : ne pas éditer. De même `public/admin/sveltia-cms.js` et
  `public/admin/chunks/` (copiés du paquet npm, version figée dans
  `package.json` : monter de version = changer ce numéro). `tsconfig.json`
  exclut `public/admin/` : `astro check` sur ce JS minifié épuise la mémoire.
- `/admin` n'est jamais indexé : `noindex` dans `index.html` et `X-Robots-Tag`
  dans son `.htaccess`, mais **pas** de `Disallow` dans `robots.txt` (un robot
  qui ne peut pas explorer ne lit pas le `noindex`). Hors sitemap d'office
  (fichiers de `public/`, pas des pages Astro).
- Les données Scryfall sont récupérées **au build**, cache 30 j dans `site/.cache/`.
  `warm-scryfall-cache.mjs` (pre-build) les pré-remplit séquentiellement : sans lui,
  le build parallèle d'Astro se fait rate-limiter par Scryfall et les cartes
  s'affichent sans illustration, en silence. Le cache expire à 30 j — le script
  rafraîchit aussi les entrées périmées.
- **`npm run check` est propre** : 0 erreur, 0 avertissement, 2 hints. `npm run lint`
  y ajoute `tsc --noEmit`, tout aussi propre (mesuré le 5 novembre 2026, Astro 7).
  C'est la référence : une erreur qui apparaît est une régression du changement en
  cours, pas un héritage. Chiffre à remesurer avant de le citer.
- **`compressHTML: true` est voulu** (`astro.config.ts`) : la valeur par défaut
  d'Astro 7, `'jsx'`, retire les espaces entre éléments écrits sur des lignes
  séparées, et les libellés se collaient (« RèglesBanlist »).
- **`npm install` ou `npm audit fix` peut retirer du lockfile les binaires de
  rolldown** (bug npm des dépendances optionnelles), et le build échoue avec
  « Cannot find native binding ». Vérifier que `node_modules/@rolldown` contient un
  `binding-*` ; sinon `rm -rf node_modules package-lock.json && npm install`.
- **Redirections** : `public/.htaccess` (racine) redirige en 301 les anciennes
  URLs WordPress non préfixées vers les routes `/fr/…`. Apache uniquement
  (l'image Docker du VPS) ; équivalent nginx en commentaire.
- **Le VPS et Scryfall partagent une adresse** : le build et le validateur
  appellent Scryfall depuis la même IP. Le cache du build est gardé entre deux
  builds (cache BuildKit), mais un build qui doit tout retélécharger peut faire
  répondre 429 au validateur pendant une minute.
- **`mod_remoteip` fait confiance à `X-Forwarded-For` seulement depuis les
  réseaux Docker** (`docker/zz-pdc.conf`) : c'est l'allow-list de proxys qui
  permet au rate limit de voir l'adresse du visiteur derrière Traefik.
- Le site est **entièrement généré au build**, « aujourd'hui » compris : un
  tournoi passé reste « à venir » jusqu'au prochain build. D'où le rebuild
  hebdomadaire (cron dans `deploy.yml`) en plus du déploiement au push.
  `hasHappened()` (`lib/tournaments.ts`) coupe le cas le plus visible : un top 8
  rempli vaut « c'est joué », donc des résultats publiés le soir même sortent
  tout de suite des « prochains tournois ». La date seule ne suffisait pas, elle
  affichait Endstep #1 comme à venir avec son top 8 en main. Un tournoi passé
  **sans** résultats dépend toujours du build.
- Les images de cartes viennent de Scryfall : prévoir toujours un repli texte
  quand l'illustration manque (leçon de la ban list, où une carte sans image
  n'était pas rendue du tout)
