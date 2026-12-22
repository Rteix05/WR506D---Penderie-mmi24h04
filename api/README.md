# Penderie — API

Back-end de Penderie : **Symfony 7.4 LTS + API Platform 5 + PostgreSQL 17**, lancé dans Docker.
Les choix techniques et leurs raisons sont détaillés dans `docs/PENDERIE_STACK_TECHNIQUE.html`, le modèle de données dans `docs/PENDERIE_MODELE_DONNEES_V2.html`.

## Prérequis

- Docker Desktop (avec Docker Compose v2).
- C'est tout : PHP, Composer et PostgreSQL tournent dans les conteneurs. Un PHP installé sur le poste n'est pas utilisé.

## Démarrer

```bash
cd api
docker compose up -d --build
```

Au premier lancement, le conteneur installe les dépendances Composer : compter une à deux minutes avant que l'API réponde. Suivre l'avancement avec `docker compose logs -f php`.

| Adresse | Contenu |
|---|---|
| http://localhost:8080/api | Documentation interactive (Swagger UI) |
| http://localhost:8080/api/docs.jsonopenapi | Contrat OpenAPI, source des types côté app |
| `localhost:5432` | PostgreSQL — base, utilisateur et mot de passe : `penderie` |

Depuis un téléphone sur le même Wi-Fi (app Expo), l'API se joint par l'IP du poste : `http://<IP-du-poste>:8080/api`.

Le port 8080 est modifiable si un autre projet l'occupe : `API_HTTP_PORT=8090 docker compose up -d`.

## Commandes courantes

Toutes les commandes Symfony et Composer se lancent **dans le conteneur** :

```bash
docker compose exec php php bin/console <commande>
docker compose exec php composer require <paquet>

docker compose down        # arrête les conteneurs, garde les données
docker compose down -v     # arrête et EFFACE la base et vendor/
```

## Organisation Docker

| Service | Image | Rôle |
|---|---|---|
| `php` | `dunglas/frankenphp:1-php8.4` + extensions | PHP 8.4 et serveur web dans un seul conteneur |
| `database` | `postgres:17-alpine` | Base de données |
| `redis` | `redis:7-alpine` | File des tâches IA (Messenger), cache applicatif, compteurs de la limite de scans — optionnel |
| `worker` | même image que `php` | `messenger:consume async` : les appels IA longs, hors des requêtes web — optionnel |

Le code du dossier `api/` est monté dans le conteneur : une modification est prise en compte immédiatement.
En revanche, `vendor/` et `var/` vivent dans des volumes Docker. Sous Windows, lire des milliers de petits fichiers à travers le montage rend chaque page trop lente : plus de 30 s, jusqu'à dépasser le délai d'exécution de PHP. Conséquence pratique : après un `git pull` qui modifie `composer.lock`, un simple `docker compose restart php` resynchronise `vendor/`.

Les services ajoutés par les prochaines fonctionnalités (stockage des photos, e-mails) viendront compléter `compose.yaml` avec leur feature.

### Redis et le worker (tâches IA en arrière-plan)

Les appels aux modèles d'IA durent de quelques secondes à plus d'une minute, alors qu'une requête web est coupée à 30 s. Le **worker** Messenger les fait en arrière-plan : le scan asynchrone (`?async=1`) et la pré-analyse des signalements et des litiges. La file est dans **Redis**, qui porte aussi le cache applicatif et la limite de 20 scans par heure et par compte.

- `docker compose up -d --build` démarre les quatre services. Le worker attend que `php` ait fini `composer install`. Il s'arrête de lui-même toutes les heures (`--time-limit=3600`) ou au-delà de 256 Mo, et Docker le relance avec le code à jour. Après une modification du code d'un handler : `docker compose restart worker`.
- Suivi : `docker compose logs -f worker`. Messages en échec (après 2 nouvelles tentatives) : gardés en base, `messenger_messages` ; `bin/console messenger:failed:show`, puis `messenger:failed:retry`.
- **Sans Redis** : `REDIS_URL=` (vide) dans `.env.local`, puis `bin/console cache:clear`, et `docker compose up -d php database`. L'API fait alors tout dans la requête, comme avant (config/packages/redis.php) :

| | avec `REDIS_URL` | sans `REDIS_URL` | tests |
|---|---|---|---|
| Messenger (`async`) | Redis, traité par le worker | `sync://`, traité dans la requête | `in-memory://` |
| `cache.app` | Redis | système de fichiers | `array` |
| limiteur `scan` | Redis | APCu (mémoire du serveur) | système de fichiers |

| Variable | Valeur par défaut (`.env`) | Rôle |
|---|---|---|
| `REDIS_URL` | `redis://redis:6379` | Active Redis ; vide = sans Redis. Lu à la compilation du conteneur : `cache:clear` après un changement. |
| `MESSENGER_TRANSPORT_DSN` | `${REDIS_URL}/messages` | Le flux Redis de la file `async`. |

### Lenteur sous Windows : couper le mode debug

Même avec `vendor/` et `var/` en volumes, le code (`src/`, `config/`, `templates/`) reste monté depuis Windows, où chaque fichier met 35 à 150 ms à être relu. En mode debug, Symfony vérifie à chaque requête qu'aucun de ces fichiers n'a changé : mesuré le 10/11, 11 s rien que pour parcourir `src/`, et environ **30 s par requête** pour l'API comme pour le back-office. Sans debug, une requête prend moins d'une seconde.

Sur un poste Windows, ajouter dans `api/.env.local` (non versionné) :

```dotenv
APP_DEBUG=0
```

Contrepartie : le cache n'est plus reconstruit tout seul. Après une modification du code PHP ou des gabarits : `docker compose exec php bin/console cache:clear`. Le back-office reste servi en dev (`asset_mapper.server` activé en `when@dev`). Les tests ne sont pas concernés : ils tournent dans l'environnement `test`. La vraie solution serait de cloner le projet dans le système de fichiers de WSL 2 plutôt que sur `C:`.

## Base de données

Les entités suivent le modèle de données V2 (`docs/PENDERIE_MODELE_DONNEES_V2.html`). Chaque domaine arrive avec sa migration :

```bash
docker compose exec php php bin/console doctrine:migrations:migrate
```

Les contraintes `CHECK` (listes de valeurs des énumérations, règles de tutelle) sont écrites à la main dans les migrations : Doctrine ne sait pas les générer. Après avoir modifié une entité, `doctrine:migrations:diff` produit le SQL des tables, et il faut y ajouter les `CHECK` correspondants.

Les référentiels (catégories système, échelles de tailles, marques de la liste prédéfinie, couleurs, styles) ne sont pas dans les migrations : ils se chargent avec une commande **idempotente**, qui crée ce qui manque, met à jour ce qui existe et ne supprime jamais rien. À lancer après les migrations, et à relancer sans risque après avoir complété une liste de `src/ReferenceData/` :

```bash
docker compose exec php php bin/console app:reference-data:load
```

Une base de test, `penderie_test`, se crée et se migre avec `APP_ENV=test` :

```bash
docker compose exec -e APP_ENV=test php php bin/console doctrine:database:create --if-not-exists
docker compose exec -e APP_ENV=test php php bin/console doctrine:migrations:migrate -n
```

## Authentification

JWT (LexikJWTAuthenticationBundle) : un jeton d'accès de 15 minutes, gardé en mémoire par l'application, et un jeton de rafraîchissement (gesdinet/jwt-refresh-token-bundle, 30 jours, à usage unique) rangé dans le coffre sécurisé du téléphone.

| Route | Rôle |
|---|---|
| `POST /api/auth/register` | Crée le compte et son premier profil (adulte, par défaut). |
| `POST /api/auth/login` | `{email, password}` → `{token, refreshToken}`. |
| `POST /api/auth/refresh` | `{refreshToken}` → une nouvelle paire ; l'ancien jeton de rafraîchissement ne sert plus. |
| `GET /api/me` | Le compte, ses profils, et le profil actif. |

Toutes les autres routes `/api` exigent l'en-tête `Authorization: Bearer <token>`. Le jeton identifie un **compte** ; le **profil** qui agit se choisit par l'en-tête `X-Profile: <id du profil>` (sans en-tête : le profil par défaut). Un profil d'un autre compte, ou suspendu, est refusé (403).

Les clés et la passphrase ne sont jamais commitées : `docker-entrypoint.sh` génère la passphrase dans `.env.local` et les paires de clés dans `config/jwt/` (dev) et `config/jwt/test/` (tests) au démarrage du conteneur.

## Emplacement d'un objet

Un objet ou un vêtement est rangé dans une cascade **pièce › rangement › conteneur** : la pièce est obligatoire, le reste facultatif.

- À la **création** (`POST /api/items`, `POST /api/garments`), on peut donner `room`, `storage` et `box`. Le conteneur impose sa pièce et son rangement ; un rangement d'une autre pièce est refusé (422, `ValidLocation`) ; ranger dans la pièce de quelqu'un d'autre est refusé (403).
- **Ensuite**, l'emplacement ne change que par un déplacement (`LocationMover`, qui écrit l'historique) : un `PATCH` ne le modifie pas.

| Route | Rôle |
| --- | --- |
| `POST /api/items/{id}/move`, `POST /api/garments/{id}/move` | `{room, storage?, box?}` : range l'objet ailleurs. Un conteneur impose sa pièce et son rangement (`room` devient facultative) |
| `POST /api/boxes/{id}/move` | `{room, storage?}` : déplace le conteneur et tout ce qu'il contient |
| `POST /api/storages/{id}/move` | `{room}` : déplace le meuble, ses conteneurs et tout ce qui est rangé dessus ou dedans |
| `GET /api/possessions/moves?possession=` | l'historique d'un objet (IRI) : les emplacements **quittés**, du plus récent au plus ancien, avec qui l'a déplacé et pourquoi (`MANUAL_MOVE`, `BOX_MOVED`, `LOAN_RETURN`) |

Déplacer un objet demande de pouvoir le modifier (son propriétaire, son tuteur) et de pouvoir ranger dans la pièce d'arrivée (403 sinon). Un rangement d'une autre pièce est refusé (422). Un conteneur ou un meuble ne se déplace que par celui qui l'a créé : en colocation, on ne déménage pas les affaires des autres avec. Un objet prêté se déplace aussi : c'est sa place habituelle, il y revient au retour. Un vêtement « à compléter » se range en le complétant (422).

## Photos

Une photo appartient à un objet ou à un vêtement (galerie : `ItemMedia`, `GarmentMedia`).

| Route | Qui | Ce que ça fait |
|---|---|---|
| `POST /api/items/{id}/photos`, `POST /api/garments/{id}/photos` | qui peut **modifier** le bien (propriétaire, tuteur) | multipart, champ `image` : JPEG, PNG ou WebP, 8 Mo au plus, 12 photos par bien. Le type est lu dans les octets. La première photo devient la principale. |
| `GET /api/media/{id}` | qui peut **voir** un bien qui l'utilise | le fichier, en cache **privé** (jamais sur un proxy). Pour les autres : 404, on ne révèle pas qu'une photo existe. |

Chaque bien renvoie `photos` : les URL de `GET /api/media/{id}`, la principale d'abord. Le champ est absent pour un lien public sans compte, puisque la lecture exige un jeton.

Les fichiers sont sur le disque, dans `MEDIA_DIR` (`var/media` en dev, `var/test-media` en test), un dossier par mois. La base ne garde que le chemin : passer à un stockage objet (S3, MinIO) ne touchera que `MediaStorage`.

## Marques

La liste des marques est prédéfinie et vérifiée (`app:reference-data:load`), mais on peut ajouter la sienne :

- `POST /api/brands` `{ "name": "Trapstar" }` : **trouver ou créer**. Si une marque de même slug existe (« TRAPSTAR », « Trap Star »), elle est renvoyée (200). Sinon, elle est créée **non vérifiée** et rattachée au profil actif (201). Nom vide, sans lettre ni chiffre, ou de plus de 80 caractères : 422.
- `GET /api/brands` : la liste vérifiée, plus les marques que le profil actif a ajoutées. Celles des autres n'y figurent pas tant que l'admin ne les a pas validées, mais elles restent lisibles par leur IRI sur un vêtement.

## Partage et visibilité

Tout est **privé par défaut**. Un partage ouvre l'accès, à trois niveaux : rien < **Lire** (`READ`) < **Modifier** (`EDIT`). Les règles sont dans `ResourceAccess` (décisions du 30/09, section « Qui voit quoi » du MDD) :

- **Lire** : voir l'objet, et commenter entre amis. Abonnés et lien : lecture seule, sans commentaires.
- **Modifier** : seulement pour des amis **nommés**. On ne modifie jamais directement : on **propose** (déposer un objet dans la pièce, ajouter au moodboard, corriger le nom ou la description), et le propriétaire valide. On peut repartager, en lecture seule ; l'objet reste celui du propriétaire (« repartagé par… »).
- **Personnel** (`personal: true`) : jamais visible par un autre, jamais partageable, caché même dans une pièce ou par un lien partagés.
- Qui n'est pas propriétaire (ou tuteur) ne reçoit **jamais** les champs privés : notes, date et valeur d'achat, provenance, adresse du logement. L'emplacement (pièce / rangement / conteneur) n'est montré qu'au foyer et aux colocs qui voient la pièce — jamais à un ami, un abonné ou un lien (`PrivateFieldsNormalizer`).
- Chaque ressource renvoie un champ `access` (`ADMIN`, `EDIT`, `VIEW`) : la case du tableau des droits pour celui qui regarde, pour n'afficher que les gestes permis.
- L'amitié et l'abonnement sont vérifiés **à chaque requête** : retirer un ami coupe l'accès tout de suite.

| Route | Rôle |
|---|---|
| `POST /api/shares` | `{targetType: ITEM\|GARMENT\|ROOM\|STORAGE\|BOX\|PLACE\|OUTFIT\|COLLECTION, targetId, audience: SPECIFIC\|FRIENDS\|FOLLOWERS\|LINK, accessLevel?, recipients?: [profileId], expiresAt?}` |
| `GET /api/shares` | Mes partages (de mes affaires, ou faits par moi), avec le jeton des liens. |
| `GET /api/shares/received` | Ce qu'on me partage et que je peux voir maintenant. |
| `DELETE /api/shares/{id}` | Révoquer (le propriétaire, son tuteur, ou l'auteur du partage). |
| `GET /api/links/{token}` | **Sans compte** : ce que montre un lien actif (nom, description, état ; rien de privé). 404 si révoqué ou expiré. |
| `POST /api/contributions` | Proposer : `PLACE_POSSESSION`, `ADD_COLLECTION_ENTRY` ou `EDIT_FIELDS` (voir `ContributionController`). |
| `GET /api/contributions` | `{toReview, mine}` : à valider, et mes propositions. |
| `POST /api/contributions/{id}/accept` · `/reject` · `/withdraw` | Le propriétaire (ou son tuteur) accepte ou refuse ; l'auteur retire. |

Codes : 403 sans droit, 404 introuvable, 422 règle refusée (objet personnel, `EDIT` à une audience ouverte…), 400 valeur inconnue.

## Colocation et foyer

Le tableau des droits complet (propriétaire, coloc, profil +18 / −18 du même compte, amis, abonnés, public) est dans `docs/PENDERIE_DROITS_v2.xlsx` et dans la section « Colocation et foyer » du MDD. `ResourceAccess::level()` le traduit en code ; `RightsTableTest` le vérifie case par case.

**Colocation** : un logement a des **membres**, tous admins (son créateur est le premier). Être membre ne donne aucun droit sur les affaires des autres.

- Une pièce est **commune** par défaut : chaque coloc la voit, la modifie directement (nom, type, rangements) et y range ses affaires, sans toucher à celles des autres.
- Son créateur peut la **fermer** : seuls lui et les colocs qu'il autorise la voient. Il la rouvre ; s'il a quitté le logement, n'importe quel membre le peut.
- **Unanimité** pour inviter quelqu'un, supprimer le logement ou une pièce commune. Le demandeur vote oui d'office, l'invité vote aussi, un seul « non » rejette, le dernier « oui » applique la décision.
- On ne supprime qu'un logement ou une pièce **vide** (409 sinon). En coloc, un `DELETE` direct sur le logement ou une pièce commune répond 409 : passer par une décision.
- **Partir** : ses affaires partent avec soi (`TAKE`, déplacement tracé) ou passent à un coloc (`TRANSFER`, jamais un objet personnel, prêté ou en vente).

| Route | Rôle |
|---|---|
| `GET /api/places/{id}/members` | Les membres du logement. |
| `GET /api/places/{id}/decisions` | Les décisions du logement. |
| `POST /api/places/{id}/decisions` | `{kind: INVITE_MEMBER, inviteeId}` \| `{kind: DELETE_PLACE}` \| `{kind: DELETE_ROOM, roomId}` |
| `GET /api/place_decisions/awaiting` | Les décisions qui attendent mon vote (dont les invitations reçues). |
| `POST /api/place_decisions/{id}/approve` · `/reject` · `/cancel` | Voter oui, non ; le demandeur annule. |
| `POST /api/places/{id}/leave` | `{mode: TAKE, roomId}` (une de mes pièces, ailleurs) \| `{mode: TRANSFER, heirId}` (un coloc). |
| `POST /api/rooms/{id}/close` · `/open` | Fermer / rouvrir une pièce. |
| `POST /api/rooms/{id}/allowed` · `DELETE /api/rooms/{id}/allowed/{profileId}` | `{profileId}` : autoriser / retirer un coloc dans sa pièce fermée. |

**Foyer** (profils d'un même compte) : ils voient tout ce qui appartient aux autres, sauf le personnel. Un adulte **propose** des modifications (`POST /api/contributions`, sans partage) sur les objets, pièces, rangements et catégories ; un mineur sur les rangements et catégories. Le propriétaire valide.

Codes : 409 « Situation bloquante » (pas vide, décision requise), 422 règle refusée, 403 sans droit.

## Profils du compte

Un compte, c'est une connexion et plusieurs identités (MDD). Il y a l'adulte qui s'est inscrit, ses enfants (`CHILD`, sous tutelle) et les proches qu'il gère (`RELATIVE`, majeurs). Chaque profil a sa propre penderie, et l'app choisit le profil actif par l'en-tête `X-Profile`.

| Route | Qui | Rôle |
| --- | --- | --- |
| `GET /api/account/profiles` | tout profil du compte | les profils du compte : identité, tuteur, compteurs (objets, vêtements, prêts en cours), et `canManage` / `canDelete` pour le profil actif |
| `POST /api/account/profiles` | un adulte | `{type: CHILD \| RELATIVE, firstName, dateOfBirth, lastName?, displayName?, username?}`. Le créateur devient le tuteur. Sans nom, le profil prend celui du tuteur ; sans identifiant, l'API en propose un libre (`noe.4821`). Un enfant est mineur, un proche est majeur |
| `PATCH /api/account/profiles/{id}` | un adulte du compte ; le profil lui-même pour `displayName` et `bio` | identité. `type` : seul un enfant devenu majeur passe proche |
| `GET /api/account/profiles/{id}/permissions` | tout profil du compte | le mode de chaque permission, sa valeur par défaut, et `custom` s'il s'agit d'une exception |
| `PUT /api/account/profiles/{id}/permissions` | un adulte du compte, jamais le profil lui-même | `{modes: {SELL: "DENIED", …}}`. Une permission remise à la valeur par défaut de son type perd son exception |

« Un adulte du compte » vient du MDD : les permissions se règlent par « le tuteur du profil, ou un profil ADULT du même compte ». Les deux parents gèrent donc l'enfant. Un autre compte reçoit 404.

## Supprimer un profil

`DELETE /api/profiles/{id}` : le tuteur supprime le profil d'un enfant ou d'un proche géré par le compte (`ProfileDeleter`, procédure du MDD).

- **Au tuteur** : objets, vêtements, médias, logements, collections, tenues, catégories personnelles (fusionnées si le tuteur en a une de même nom).
- **Au profil fantôme** : ce qui concerne des tiers — prêts terminés, commandes, commentaires, publications, annonces, et leurs journaux.
- **Supprimé avec le profil** : relations, préférences, suggestions, notifications.
- **Bloqué (409)** tant qu'un prêt est en cours ou qu'une commande n'est pas terminée ; les prêts pas encore remis sont annulés.
- La suppression d'un profil **adulte** n'est pas encore définie (422).

## Scan par IA (OpenRouter)

`POST /api/scans/analyze` (multipart : `kind` = `PHOTO` ou `LABEL_OCR`, `image` = JPEG/PNG/WebP ≤ 8 Mo) envoie la photo à un modèle de vision via [OpenRouter](https://openrouter.ai) et renvoie de quoi pré-remplir la fiche. Chaque scan, réussi ou non, est tracé dans `Scan`.

**Clé API** (gratuite, aucune carte bancaire) :

1. Créer un compte sur https://openrouter.ai, puis **Settings → Keys** (https://openrouter.ai/settings/keys) → *Create key*.
2. Dans **Settings → Privacy** (https://openrouter.ai/settings/privacy), autoriser les fournisseurs des modèles gratuits (*free endpoints that may train on inputs*). Sinon tous les modèles `:free` répondent 404 et le scan échoue.
3. La mettre dans `api/.env.local` (jamais commité) : `OPENROUTER_API_KEY=sk-or-v1-...`

Les modèles sont essayés dans l'ordre de `OPENROUTER_SCAN_MODELS` (`.env`) : quota dépassé, modèle retiré, panne ou réponse illisible → modèle suivant. Limites des modèles gratuits : ~20 requêtes/minute et 50/jour (1 000/jour une fois 10 $ de crédits achetés sur le compte).

Pour tester depuis le téléphone : écran **Tester le scan** de l'app (`app/src/app/scan.tsx`).

**Scan asynchrone** (pour une prochaine version de l'app ; l'app actuelle reste en synchrone) :

- `POST /api/scans/analyze?async=1`, même corps : réponse **202** immédiate, `{scanId, state: "pending"}` et un en-tête `Location`. La photo attend dans `var/scan-queue` (volume partagé avec le worker), jamais dans Redis, et elle est effacée dès l'analyse faite.
- `GET /api/scans/{id}` : `state` = `pending` | `done` | `failed`, avec `status`, `model`, `suggestion` et `error` comme la réponse synchrone. Seulement les scans du profil actif.
- Le worker utilise le même `ScanAnalyzer` que la voie synchrone : même trace `scan` (modèle, échecs, temps), mais 90 s de budget au lieu de 24. Un scan en attente a le statut `PENDING`, exclu des statistiques de fiabilité.

**Limite de débit** : 20 scans par heure et par compte (fenêtre glissante, limiteur `scan`), en synchrone comme en asynchrone. Une photo refusée (format, taille, code-barres) ne compte pas. Au-delà : **429**, en-tête `Retry-After` (secondes) et `detail` dans la langue du compte (`translations/api+intl-icu.*.yaml`).

## Look du jour

Une photo de soi (`DailyLook`, une par profil et par jour), et sur cette photo un point par vêtement porté (`LookTag`). Chaque point désigne un vêtement du dressing, choisi par l'utilisateur ; il n'y a pas d'IA. Les modèles gratuits étaient trop lents et trop souvent saturés pour un geste aussi fréquent.

Un vêtement porté qui n'est pas encore dans le dressing s'ajoute d'un simple titre : il est créé « à compléter » (`Garment::sketch`, `incomplete: true`), sans catégorie ni pièce, et se termine plus tard (voir ci-dessous). Un point est confirmé (`CONFIRMED`) dès sa création ; les états `MATCHED`, `NEW` et `UNKNOWN` ne servent plus qu'aux points des anciens looks.

**Vêtement à compléter.** C'est la seule exception à la règle « une catégorie et une pièce » : la création par `POST /api/garments` les exige toujours. Il apparaît dans `GET /api/garments` avec `incomplete: true`, `category` et `room` nuls. `POST /api/garments/{id}/complete {category, room, storage?, box?}` lui donne sa catégorie et le range : ce sont les deux informations qu'un `PATCH` n'écrit pas. Le reste (taille, couleurs, marque…) passe ensuite par le `PATCH` habituel. Il ne se déplace pas avant d'être rangé, et un vêtement déjà complet ne se « complète » pas (422).


Le look est destiné à un post Instagram en deux images (la photo avec ses points, puis les vêtements). L'API ne publie rien : elle tient l'état du look, `TAGGING` › `READY` › `POSTED`. Pour passer à `READY`, chaque point doit désigner un vêtement. Le passage à `READY` note aussi le port de chaque vêtement ce jour-là (`WearLog`), ce que le moteur de suggestion utilise. Un look `POSTED` ne se modifie plus.

| Route | Rôle |
| --- | --- |
| `GET /api/looks/today` | `{look}` : le look du jour du profil, ou `null` |
| `GET /api/looks` | ses looks, du plus récent au plus ancien |
| `POST /api/looks` | multipart, champ `image` : crée le look du jour. Répond 409 s'il en existe déjà un |
| `GET`, `PATCH`, `DELETE /api/looks/{id}` | `PATCH {status?, caption?}` change l'état ou la légende (2 200 caractères au plus). `DELETE` supprime aussi la photo |
| `POST /api/looks/{id}/tags` | `{x, y, garment}` (de 0 à 1 depuis le coin haut gauche ; un vêtement visible, même emprunté) ou `{x, y, name}` (crée un vêtement à compléter). 12 points au plus |
| `PATCH /api/looks/{id}/tags/{tagId}` | `{garment: "/api/garments/{id}"}` : le vêtement du point. Il peut être emprunté, il suffit de pouvoir le voir |
| `DELETE /api/looks/{id}/tags/{tagId}` | retire le point |

Un look n'est visible que par son propriétaire et son tuteur : les autres reçoivent 404, sa photo comprise, sauf s'il est publié dans le fil (ci-dessous). Un point ne se modifie que lorsque le look est en préparation (`TAGGING`).

## Suggestions de tenues

L'écran « Ta tenue » de l'app (maquette `docs/suggestion-v2.png`) propose une tenue pour une occasion (quotidien, travail, sport, soirée), d'après la météo du jour, les vêtements disponibles, les goûts et ce qui a été porté récemment. Le moteur a trois volets :

1. **La météo** (`WeatherProvider`) : [Open-Meteo](https://open-meteo.com), gratuit, sans clé ni compte. On utilise la position du téléphone si l'utilisateur l'accepte (arrondie à 0,01°, soit environ 1 km), sinon la ville de son logement, retrouvée par le géocodage d'Open-Meteo à partir de l'adresse. Réponse en cache 30 minutes par lieu. En cas de panne, la suggestion se fait sans météo, jamais en erreur.
2. **Les règles** (`OutfitEngine`, code pur, testé dans `tests/Unit/OutfitEngineTest.php`) :
   - chaque vêtement trouve sa place selon sa catégorie : haut, bas, robe ou costume, couche du dessus, chaussures, accessoire chaud ;
   - règles fermes : pas de sport au travail ni en soirée, pas de vêtement de soirée le jour, pas de costume ni de jean au sport, ni short ni sandales sous 18 °C ressentis ;
   - chaque pièce est notée : chaleur face à la température, imperméable s'il pleut, usage adapté à l'occasion, couleurs et styles aimés ou non (`ColorPreference`, `StylePreference`), porté récemment (`WearLog`, rempli par le look du jour) ou déjà proposé ;
   - le moteur assemble des tenues (haut + bas, ou robe ; chaussures ; couche du dessus s'il fait frais ou humide ; accessoire chaud s'il fait froid). L'accord des couleurs (neutres, ou un seul accent) et un style commun au haut et au bas rapportent des points ;
   - il garde les quatre meilleures tenues, assez différentes entre elles.
3. **L'IA** (`OutfitChooser`) : parmi ces candidates, un modèle de langage choisit celle qui va le mieux ensemble et dit pourquoi en une ou deux phrases, dans la langue de l'utilisateur. Il passe par OpenRouter, avec la même chaîne de modèles gratuits que le scan, en texte seul, et 12 s au plus. Les règles garantissent le « jamais absurde », l'IA apporte le goût. Si elle ne répond pas, la tenue la mieux notée par les règles est gardée (`source` : `RULES` au lieu de `AI`).

Les vêtements écartés par « Je n'aime pas » (`GarmentExclusion`) ne sont plus proposés, tout comme ceux prêtés, vendus ou supprimés.

| Route | Rôle |
|---|---|
| `GET /api/outfit-suggestions/current` | la suggestion du jour encore ouverte, ou `null` |
| `POST /api/outfit-suggestions` | `{occasion, latitude?, longitude?, locale?}` → une tenue (201) ; 422 si le dressing n'a ni haut + bas, ni robe |
| `POST /api/outfit-suggestions/{id}/next` | « Nouvelle tenue » : même occasion, autres pièces principales ; l'ancienne passe `REPLACED` |
| `POST /api/outfit-suggestions/{id}/swap` | `{garment, dislike?}` : « Remplacer » une pièce par la meilleure autre de la même place ; avec `dislike`, elle est aussi écartée des prochaines suggestions |
| `POST /api/outfit-suggestions/{id}/accept` | `{name?}` : « J'aime cette tenue », qui devient une `Outfit` du dressing, liée à la suggestion |

Chaque suggestion garde son explication (`OutfitSuggestion.explanation`) :
- la météo complète ;
- les raisons, en codes et valeurs (`weather`, `noWeather`, `occasion`, `notWorn`, `harmony`, `liked`, `ai`) que l'app met en phrases en français, en anglais ou en japonais ;
- la source, le modèle, le nombre de candidates et la note.

Garder les suggestions à part des tenues (MDD) permet de mesurer le taux d'acceptation.

## Fil d'actualité

Le fil de Penderie (maquette, section « 16 — Fil d'actualité »), commencé par le look du jour. Une publication (`Post`) s'adresse à des amis (`FRIENDS`) ou à des abonnés, amis compris (`FOLLOWERS`). Les abonnés ne commentent pas (MDD).

**Publier un look.** Comme le prévoit le MDD, une publication met en avant une ressource et crée le partage qui y donne accès. Pour un look, cette ressource est une tenue (`Outfit`) faite de ses vêtements. Ses vêtements deviennent donc visibles, en lecture, par l'audience de la publication (`ResourceAccess` : « un look partagé qui le porte »), et seulement par elle. Supprimer la publication révoque ce partage : les vêtements redeviennent privés.

**Les points sont des mentions.** Comme sur Instagram, chaque point donne le nom du vêtement ; `canView` dit si on peut ouvrir sa fiche. Les détails (marque, taille, couleurs, photo) ne sont envoyés qu'à ceux qui peuvent l'ouvrir.

| Route | Rôle |
| --- | --- |
| `POST /api/looks/{id}/publish` | `{audience: FRIENDS \| FOLLOWERS, body?}` : publie un look prêt (`READY` ou `POSTED`), une seule fois. Le texte reprend la légende du look par défaut |
| `GET /api/feed?before=` | `{posts, next}` : les publications que je peux voir (les miennes, celles de mon foyer, de mes amis, des comptes que je suis), 20 par page. `next` se passe en `before` pour la page suivante |
| `GET`, `DELETE /api/posts/{id}` | une publication ; seul son auteur la supprime (le texte reste en base, la publication disparaît du fil) |
| `GET /api/profiles/{id}/page` | la page d'un profil vue par moi : `relation` (moi, foyer, ami, abonné), ses publications visibles, et les vêtements qu'elles me montrent |

L'audience est vérifiée à chaque lecture : retirer un ami lui cache aussitôt les publications et les vêtements. La photo d'un look publié se lit par l'audience de la publication (`GET /api/media/{id}`). Un look publié ne repasse plus en préparation ; un look qui a été publié ne se supprime plus (sa photo est celle de la publication).

## Prêt d'objets

Un prêt (`Loan`) suit un cycle de vie porté par l'entité : `REQUESTED` › `ACCEPTED` › `ACTIVE` › `RETURNED`, avec les sorties `DECLINED`, `CANCELLED` et `LOST`. Chaque geste écrit une ligne du journal (`LoanEvent`) avec son auteur. Le retard n'est pas un statut : c'est un prêt `ACTIVE` dont la date de retour est passée (`overdue`), et repousser la date l'annule aussitôt.

| Route | Rôle |
| --- | --- |
| `GET /api/loans?role=&open=` | mes prêts, du plus récent au plus ancien. `role` : `lender` (ce que je prête) ou `borrower` (ce que j'emprunte) ; `open=1` : en cours (demandés, acceptés, chez l'emprunteur), `open=0` : l'historique |
| `GET /api/loans/{id}` | un prêt et son journal (`events`) ; seules les parties et leur tuteur l'ouvrent (404 sinon) |
| `GET /api/loans/candidates` | à qui je peux prêter : mes amis et les autres profils de mon compte (`household`) |
| `GET /api/possessions/loans?possession=` | l'historique des prêts d'un objet (IRI), pour son propriétaire |
| `POST /api/loans` | `{possession, borrower, dueDate?, note?}` : le propriétaire prête de lui-même, le prêt naît `ACCEPTED` |
| `POST /api/loans/request` | `{possession, note?}` : quelqu'un qui voit l'objet (partagé avec lui) demande à l'emprunter |
| `POST /api/loans/{id}/accept` · `/decline` | le prêteur répond à une demande : `{dueDate?}` ou `{reason?}` |
| `POST /api/loans/{id}/received` | l'emprunteur a l'objet en main : le prêt devient `ACTIVE`, l'objet `LENT`, et son état du moment est noté |
| `POST /api/loans/{id}/due-date` | `{dueDate: "AAAA-MM-JJ" \| null}` : le prêteur repousse ou retire la date de retour |
| `POST /api/loans/{id}/declare-return` | `{note?}` : l'emprunteur dit l'avoir rendu ; le prêteur confirme ensuite |
| `POST /api/loans/{id}/confirm-return` | `{condition?, note?, room?, storage?, box?}` : le prêteur constate l'état (pire qu'au départ : `DAMAGE_REPORTED`) ; avec une pièce, l'objet est rangé là (déplacement tracé, raison `LOAN_RETURN`) |
| `POST /api/loans/{id}/lost` | le prêteur déclare l'objet perdu : il passe `LOST` |
| `POST /api/loans/{id}/cancel` | l'un ou l'autre annule, tant que l'objet n'a pas été remis |

**Les règles.** On ne prête qu'à un ami ou à un profil de son compte, jamais à soi-même. Seul un objet disponible se prête : un objet prêté, perdu ou vendu ne se re-prête pas, ce qui interdit aussi le sous-prêt (seul le propriétaire prête, et l'emprunteur ne l'est pas). Un objet en vente ne se prête pas (409), un objet déjà promis ou déjà chez quelqu'un ne se promet pas à un second (409), et on ne demande pas deux fois le même objet (409). Un geste fait par la mauvaise partie répond 422.

**Sur la fiche.** Un objet prêté porte `lentTo` {`loan`, `borrower`, `dueDate`, `overdue`} : « Chez Bruno, retour le 12 », pour son propriétaire seulement. L'emplacement habituel ne change pas pendant le prêt : au retour, l'objet retrouve sa place, ou celle que le prêteur choisit.

**Profil enfant.** `LOAN_LEND` et `LOAN_BORROW` demandent l'accord du tuteur : tant que ce parcours n'est pas exposé, un enfant ne prête ni n'emprunte (403). Un adulte peut prêter au profil de son enfant (foyer).

## Amis et abonnements

| Route | Rôle |
|---|---|
| `GET /api/people/search?q=` | trouver quelqu'un par identifiant ou nom affiché (au moins 2 caractères), avec la relation actuelle |
| `GET /api/friends` | mes amis |
| `GET /api/friends/requests` | demandes reçues et envoyées, en attente |
| `POST /api/friends/requests` | `{profile}` : demander. Si l'autre m'avait déjà demandé, c'est accepté d'emblée |
| `POST /api/friends/requests/{id}/accept` · `/decline` | le destinataire, ou son tuteur pour un profil enfant |
| `DELETE /api/friends/requests/{id}` | retirer sa demande |
| `DELETE /api/friends/{profileId}` | ne plus être amis (sans prévenir l'autre ; les partages ne changent pas) |
| `GET /api/follows` | mes abonnements et mes abonnés |
| `POST /api/follows` · `DELETE /api/follows/{profileId}` | s'abonner, se désabonner (permission `FOLLOW`) |
| `GET /api/approvals` · `POST /api/approvals/{id}/approve` · `/reject` | l'accord du tuteur |

**Profil enfant.** Quand la permission `FRIEND_ADD` d'un enfant est « avec accord », sa demande crée une `ApprovalRequest`. Le tuteur reçoit « Demande pour Noé », et l'autre profil ne voit rien avant l'accord. Une demande reçue par un enfant prévient aussi son tuteur, qui peut répondre à sa place. Les profils d'un même compte ne deviennent pas amis : ils forment déjà un foyer. La page d'un profil (`GET /api/profiles/{id}/page`) porte la relation complète : `friend`, `request {id, direction, awaitingGuardian}`, `following`, `followsMe`.

Chaque geste notifie l'autre : `FRIEND_REQUEST`, `FRIEND_ACCEPTED`, `FOLLOW_NEW`, ou `FOLLOW_MUTUAL` si l'abonnement devient réciproque.

## Notifications et push

Toute notification enregistrée en base (`Notification`) apparaît dans l'app (`/api/notifications`) **et** part en push. Cela couvre les prêts, les rappels, les commentaires, les amis, les abonnements, les partages, les propositions et la modération. `PushOnNotificationSubscriber` relève chaque notification créée, et `PushSender` l'envoie après la réponse (`kernel.terminate`) ou à la fin d'une commande (`console.terminate`). L'envoi passe par **Expo Push** (`https://exp.host/--/api/v2/push/send`), sans clé côté API.

- **Contenu** : le push reprend le titre, le texte et les données de la notification, plus `notificationId` et `profileId`. Toucher le push ouvre donc le même écran que dans l'app, sur le bon profil du compte, et marque la notification lue.
- **Appareils** : `PUT /api/device-tokens {token, platform}` à chaque ouverture de l'app, `DELETE` à la déconnexion. Le jeton appartient au compte : il sert à tous ses profils. Un appareil qu'Expo déclare désinscrit est oublié.
- **Réglages** : `GET` et `PUT /api/notification-preferences {group, push}` règlent le push par famille (`social`, `loans`, `sales`, `family`, `moderation`), pour le profil actif. Les notifications restent toujours visibles dans l'app.
- **Côté app** : il faut un identifiant de projet Expo (EAS). Dans `app/`, `npx eas-cli init` l'écrit dans `app.json` (`extra.eas.projectId`). Sans lui, l'app garde ses notifications à l'écran mais ne reçoit pas de push. Sur iPhone, Expo Go reçoit les push ; sur Android, depuis le SDK 53, il faut un *development build*.

**Rappels de prêt** : `php bin/console app:loans:remind`, à lancer une fois par jour (cron, planificateur).
- la veille du retour, `LOAN_DUE_SOON` à l'emprunteur et au prêteur ;
- en retard, `LOAN_OVERDUE`, le lendemain de la date puis à 3, 7, 14 et 30 jours.

Relancée le même jour, la commande n'envoie rien deux fois.

## Signaler un contenu

`POST /api/reports` `{targetType, targetId, reason, description?}` : `targetType` vaut `PROFILE`, `ITEM`, `GARMENT`, `COMMENT`, `LISTING`, `COLLECTION` ou `POST` ; `reason` vaut `SPAM`, `INAPPROPRIATE`, `COUNTERFEIT`, `HARASSMENT` ou `OTHER`. On ne signale que ce qu'on voit (404 sinon), jamais son propre contenu ni celui de son compte (422), et une seule fois tant que le premier signalement n'est pas traité (409). Le signalement (`Report`, V2 du MDD) garde une référence souple à sa cible : il survit à la suppression du contenu. Il se traite dans le back-office.

## Back-office

Une interface web pour les administrateurs, à part de l'app mobile : **Twig + Stimulus + Tailwind**, servie par cette même application Symfony sous `/admin`. Elle suit la maquette Figma (section back-office de « Maquette v2 », lot 26 du plugin).

- **Accès** : un compte `ROLE_ADMIN` seulement. Le pare-feu `admin` a une session et un formulaire de connexion (`/admin/connexion`, jeton CSRF) ; `AdminUserChecker` refuse les autres comptes dès le formulaire. Aucun écran ne donne ce rôle : `php bin/console app:admin:grant <email>` (et `--revoke` pour le retirer).
- **Tableau de bord** (`/admin`) : quatre indicateurs de santé, chacun avec son évolution par rapport à la période précédente — **utilisateurs actifs** (venus dans l'app ces 30 jours, `Account::lastSeenAt`, sur le total des comptes ; nouveaux comptes de la semaine), **scans réussis** sur 30 jours (et échecs de la semaine), **prêts en cours** (en retard ; remis ce mois-ci), **objets ajoutés** sur 7 jours (à la place des ventes tant que la vente n'est pas lancée : elles ont leur écran) ; les inscriptions des 7 derniers jours ; « À traiter en priorité » (signalements, litiges ouverts, prêts en retard) ; les dernières commandes. Les chiffres sont calculés par `DashboardStats`, en requêtes agrégées. `lastSeenAt` est noté à la première requête authentifiée de l'API du jour (`AccountActivitySubscriber`, une écriture par jour au plus) ; pour les comptes existants, la migration l'estime d'après leurs jetons de rafraîchissement.
- **Utilisateurs** (`/admin/utilisateurs`) : recherche (e-mail, identifiant, nom d'un profil), filtres (tous, actifs, suspendus, avec profil enfant), et la fiche d'un compte : ses profils (enfants, tuteur), son activité (objets, ventes et achats, litiges), le journal de modération. **Suspendre** écrit une `ModerationAction` BAN_ACCOUNT (journal en écriture seule) et suspend chaque profil : l'app refuse alors toute requête (`CurrentProfile`). **Réactiver** écrit RESTORE et lève les suspensions. Un motif est obligatoire ; on ne se suspend pas soi-même (`AccountModerator`). La suspension dure 7, 30 (par défaut) ou 90 jours, ou jusqu'à réactivation : échue, elle se lève toute seule à la première requête du compte (`CurrentProfile`), et la levée est journalisée. Pour mettre à jour le back-office des comptes qui ne reviennent pas, lancer chaque nuit `php bin/console app:moderation:lift-expired`.
- **Ventes et transactions** (`/admin/ventes`) : les chiffres du mois (ventes, volume, paiements réussis, remboursements) et les commandes, filtrées (payées, en livraison, remboursées, en litige) ou cherchées par numéro. En lecture seule.
- **Litiges** (`/admin/litiges`) : les litiges (ouverts d'abord) et les remboursements ; le détail d'un litige montre la chronologie de la commande et les deux parties. L'administrateur le **prend en charge**, puis le **clôt** avec une décision écrite (en faveur de l'acheteur, du vendeur, ou sans suite). Comme le dit le MDD, un litige « n'arbitre pas et ne déplace pas d'argent » : un remboursement passe par le prestataire de paiement.
- **Signalements** (`/admin/signalements`) : trois onglets (objets, contenus, commentaires) et trois états (à traiter, en cours, traités). Le détail montre le contenu signalé, le contexte et l'auteur, et propose quatre décisions (`ReportDesk`) : classer sans suite ; masquer (un commentaire est masqué, une publication retirée, une annonce retirée de la vente) ; avertir l'auteur (une notification « Avertissement de la modération ») ; suspendre son compte 30 jours. Chaque décision écrit une `ModerationAction` qui pointe vers le signalement, et le clôt. Les signalements à traiter passent en tête de « À traiter en priorité ».
- **Journal** (`/admin/journal/scans`, `/admin/journal/ia`) : deux journaux, sous le même onglet du menu.
  - **Scans** : les scans analysés par l'IA (photo, étiquette), filtrés par état (échecs, partiels, tous), période, type et modèle. En tête : volume, part d'échecs, temps moyen, 95ᵉ centile et le plus long ; puis, par modèle, combien de fois il a répondu ou échoué, son taux d'échec et son temps moyen, et les erreurs regroupées par famille (quota 429, modèle retiré 404, panne 5xx, délai dépassé, réponse illisible, rien d'exploitable). Le détail d'un scan montre la chaîne de modèles dans l'ordre (erreur, code HTTP et durée de chacun), la taille et le format de l'image, la réponse brute. Le temps total est dans `Scan.durationMs` (colonne, pour la moyenne et le centile en SQL) ; le détail par modèle dans `Scan.rawData.attempts` (`OpenRouterVision` mesure chaque appel). Les scans d'avant ce journal n'ont pas de durée.
  - **Modération IA** : chaque pré-analyse (`AiReview`), appliquée, à relire, tranchée par un admin, annulée ou en échec, avec, sur 30 jours, le taux d'accord des administrateurs (validées / tranchées) : le vrai taux de réussite de l'IA. Le détail montre le dossier exact envoyé au modèle, sa réponse brute et les appels.
- **Pré-analyse IA des signalements et des litiges** (suggestion de l'enseignant) : un modèle de langage, via OpenRouter (même chaîne de secours que le scan, en texte seul : `OPENROUTER_MODERATION_MODELS`), relit le dossier et rend un pré-verdict structuré : verdict (signalement : sans suite, avertissement, sanction — masquer ou suspendre —, ne sait pas ; litige : en faveur de l'acheteur, du vendeur, sans suite, ne sait pas), confiance de 0 à 100, résumé, justification point par point, faits du dossier retenus, message proposé pour l'utilisateur. Le dossier (`CaseFile`) contient ce qu'un administrateur regarderait : contenu et motif, autres signalements sur le même contenu, passé de modération de l'auteur, fiabilité du signalant ; pour un litige, la commande, sa chronologie, la livraison et le passé des deux parties. Pas d'e-mail, pas de nom de famille, pas d'adresse.
  - **Au-dessus du seuil** (`AI_MODERATION_THRESHOLD`, 95 par défaut), l'IA applique elle-même sa décision sur un signalement, par `ReportDesk`, au nom du compte technique « Modération IA » (`Account::AI_MODERATOR_ID`, créé par la migration, administrateur mais sans mot de passe utilisable et refusé à la connexion). **En dessous**, ou si la décision est réservée, elle résume la situation et sa proposition est présélectionnée dans le formulaire de décision ; `heldBecause` dit pourquoi elle n'a pas tranché.
  - **Garde-fous** : la confiance annoncée par un modèle n'est pas une probabilité calibrée, donc l'IA n'applique seule que ce qu'un administrateur peut défaire (classer, avertir, masquer un commentaire, suspendre). Elle ne fait que proposer pour retirer une publication ou une annonce, pour tout litige (de l'argent est en jeu), pour un signalement déjà pris en charge par un humain, et pour un dossier qui contient des phrases qui s'adressent à elle (tentative de manipulation : « ignore tes consignes… »). Les textes des utilisateurs sont passés comme des données, entre balises, avec la consigne de n'obéir à aucune instruction qu'ils contiennent.
  - **Tout est journalisé** : l'analyse (`AiReview`, même en échec : dossier envoyé, version de la consigne, modèle, appels échoués, durée, réponse brute, verdict) et l'action (`ModerationAction` au nom de « Modération IA », comme pour un humain). Un administrateur peut **valider** une décision appliquée, ou l'**annuler** avec sa raison : l'action est défaite (commentaire rétabli, avertissement retiré avec une notification à l'auteur, suspension levée, chacune par une action RESTORE), le signalement est rouvert à son nom, et il décide lui-même. Quand il tranche un dossier analysé, l'analyse est notée validée ou contredite.
  - **Quand** : depuis la page d'un signalement ou d'un litige (« Analyser avec l'IA »), ou par la pipeline planifiée, à lancer toutes les quelques minutes (cron, planificateur) : `php bin/console app:moderation:ai-review` (`--limit=10` dossiers par passage, à cause du quota des modèles gratuits ; `--retry-failed` pour repasser les échecs). Dans les deux cas, le dossier part dans la file du worker (message `ReviewCase`, `AiReviewQueue`) et y dispose de 90 s, ce qui laisse finir les modèles lents. La page du dossier affiche « analyse en cours » et se recharge toutes les 5 s jusqu'au résultat ; la pipeline ne renvoie pas un dossier déjà dans la file. Sans Redis, l'analyse se fait dans la requête (24 s), comme avant.
  - **Données personnelles** : les modèles gratuits d'OpenRouter peuvent apprendre de ce qu'on leur envoie. Le dossier est réduit au nécessaire, mais il contient les textes signalés : en production, il faudrait un modèle payant sans conservation des données, et le mentionner dans la politique de confidentialité.
- **Catégories et marques** (`/admin/categories`, deux onglets). Tout administrateur consulte ; seul le **super administrateur** (`ROLE_SUPER_ADMIN`, qui hérite de `ROLE_ADMIN`) modifie, par `ReferenceAdmin`. Donner ce rôle : `php bin/console app:admin:grant <email> --super`, ou `--super --revoke` pour revenir à un administrateur simple.
  - **Catégories** : celles de l'application, avec leurs sous-catégories et le nombre de biens rangés dessous, puis les styles et les états d'un objet. Le super administrateur peut ajouter une catégorie principale ou une sous-catégorie (pour un vêtement : chaleur et échelle de tailles), la renommer (le slug ne change pas) ou la supprimer si elle est vide. `app:reference-data:load` ne supprime jamais une catégorie ajoutée ici.
  - **Marques** : celles que les utilisateurs proposent (« à valider ») ou toutes. Le super administrateur peut valider une marque, l'ajouter (vérifiée d'emblée), la renommer, fusionner un doublon dans une autre marque (ses vêtements passent sur l'autre) ou supprimer une marque qu'aucun vêtement ne porte.
- Les actions (suspendre, réactiver, prendre en charge, clore, analyser, valider ou annuler une décision de l'IA) sont des POST protégés par un jeton CSRF.
- **Langues** : le back-office existe en français (langue source), anglais et japonais (composant Translation de Symfony). La langue se choisit dans **Paramètres** (`/admin/parametres`) et reste en session ; sans choix, celle du navigateur, sinon le français (`AdminLocaleSubscriber`, pour les seules pages `/admin` : l'API garde sa langue par défaut et ses messages de validation ne changent pas). Les textes des gabarits sont dans `translations/admin+intl-icu.<langue>.yaml` (format ICU : `{nom}`, pluriels `{count, plural, …}`) ; les messages écrits en français dans le code (messages flash, erreurs métier) sont traduits à l'affichage depuis `translations/admin_flash.<langue>.yaml`, où la clé est le texte français. Les dates et les montants suivent la langue (`admin_date`, `admin_euros`). Ce qui est enregistré (motifs, décisions, journal) reste dans la langue où il a été écrit.
- **Front** : AssetMapper (pas de Node côté API), Stimulus pour les comportements (le menu sur petit écran : `assets/controllers/sidebar_controller.js`), Tailwind 4 dont le thème reprend la charte de l'app (`assets/styles/app.css`, mêmes noms de couleurs, de rayons et de tailles).

**Données de démonstration** (base de développement seulement) : `php bin/console app:demo:back-office` ajoute de l'activité à modérer, pour voir le back-office vivant : 8 comptes inscrits ces dernières semaines (`@demo-bo.penderie.fr`, mot de passe aléatoire : on ne s'y connecte pas), une trentaine d'objets et vêtements ajoutés, des scans sur 60 jours (réussis, partiels, ratés), des prêts en cours dont deux en retard, cinq ventes à différents stades, trois litiges (ouvert, pris en charge, résolu) et six signalements (à traiter, en cours, traités). Tout passe par les méthodes métier des entités ; seules les dates sont reculées, pour que les évolutions du tableau de bord aient une période de comparaison. Il faut un compte administrateur et les référentiels ; la commande ne recharge rien si le jeu est déjà là, et refuse de tourner en production.

La feuille de style se compile avant d'ouvrir le back-office (sinon la page plante sur le CSS manquant) :

```bash
docker compose exec php make assets EXEC=          # une fois
docker compose exec php make assets-watch EXEC=    # pendant le développement
```

**Double authentification** (maquette : « Double authentification obligatoire »). Après l'e-mail et le mot de passe, le back-office demande le code à 6 chiffres d'une application d'authentification (TOTP, `scheb/2fa-bundle`). À la première connexion, un administrateur sans double authentification est conduit vers `/admin/2fa/activer` (QR code et clé), et rien d'autre ne lui est ouvert tant qu'un premier code n'a pas été vérifié ; le secret n'est enregistré qu'à ce moment. Seul le pare-feu du back-office est concerné : l'app mobile ne change pas. Téléphone perdu : `php bin/console app:admin:grant <email> --reset-2fa` (retirer l'accès efface aussi le secret).

## Tests

La suite PHPUnit tourne sur la base de test `penderie_test`, migrée et chargée de ses référentiels (voir « Base de données ») :

```bash
docker compose exec php php bin/phpunit                    # toute la suite
docker compose exec php php bin/phpunit tests/Unit         # sans base de données
docker compose exec php php bin/phpunit --filter SaleTest  # un domaine
```

- `tests/Unit/` : règles pures (calculs de montants, permissions par défaut, énumérations, slugs de marque).
- `tests/Api/` : de vraies requêtes HTTP (inscription, connexion, rafraîchissement, profil actif, droits sur l'inventaire, partage et visibilité — dont « voler les affaires du voisin »).
- `tests/Integration/` : un fichier par domaine du MDD, sur un vrai PostgreSQL. Chaque test tourne dans une transaction annulée à la fin (`dama/doctrine-test-bundle`) ; `assertDbRejects()` vérifie qu'une contrainte en base refuse bien une donnée interdite.

La CI GitHub Actions (`.github/workflows/api.yml`) rejoue tout sur chaque push et chaque PR qui touche `api/` : migrations (et leur retour à zéro), référentiels, validation du schéma, PHPUnit.

## Qualité du code

Un `Makefile` réunit les commandes. Sur le poste, elles passent par le conteneur PHP, qui contient `make` (pas besoin de l'installer sous Windows) :

```bash
docker compose exec php make help          # la liste
docker compose exec php make quality EXEC= # linters, PHPStan, audit
docker compose exec php make ci EXEC=      # qualité puis tests, comme la CI
```

| Commande | Contenu |
| --- | --- |
| `make lint` | `lint:container`, `lint:yaml`, `lint:twig`, `doctrine:schema:validate --skip-sync` |
| `make phpstan` | PHPStan **niveau 6** sur `src/` et `tests/`, avec les extensions Symfony, Doctrine et PHPUnit (`phpstan.dist.neon`) |
| `make audit` | `composer validate --strict` et `composer audit` |

La CI les lance dans un job « Qualité », en parallèle des tests. Un job « Sécurité (Snyk) » s'active quand le secret `SNYK_TOKEN` existe dans le dépôt. Le bilan complet est dans `audit.md`, à la racine du dépôt.

## Structure

```
api/
├── config/            configuration Symfony (packages/, routes/)
├── migrations/        migrations Doctrine, une par domaine du MDD
├── public/            point d'entrée HTTP (index.php)
├── src/
│   ├── ApiResource/   ressources API qui ne sont pas des entités
│   ├── Entity/        entités Doctrine, un dossier par domaine du MDD
│   │   └── Trait/     comportements partagés (createdAt / updatedAt)
│   ├── Command/       commandes console (app:reference-data:load)
│   ├── Controller/    inscription, /api/me
│   ├── Doctrine/      filtrage des listes par profil actif
│   ├── Enum/          énumérations métier (backed enums PHP)
│   ├── ReferenceData/ contenu des référentiels et son chargeur
│   ├── Repository/    requêtes Doctrine, même découpage que Entity/
│   ├── Security/      profil actif, voters, résolution des permissions
│   ├── Serializer/    propriétaire injecté côté serveur à la création
│   ├── State/         suppression douce
│   └── Validator/     contraintes métier qui lisent plusieurs lignes
├── tests/             Unit/ (sans base) et Integration/ (un fichier par domaine)
├── compose.yaml       environnement Docker
├── Dockerfile         image PHP
└── docker-entrypoint.sh
```
