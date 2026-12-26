# Publication par API

`POST /api/v1/torrents` publie un torrent au nom du porteur d’un jeton personnel, avec les mêmes règles que le formulaire web : catégorie autorisée, attributs obligatoires, file de modération, doublons.

## Activer la fonction

La route est désactivée par défaut et répond `404` après authentification. Pour l’ouvrir, renseignez dans le fichier `.env` :

```
API_TORRENT_SUBMISSION=true
API_UPLOAD_PER_MINUTE=10
```

`API_UPLOAD_PER_MINUTE` plafonne les envois par minute et par compte (10 par défaut). Chaque tentative compte, refus et doublons compris.

## Jeton avec la portée « upload »

Un jeton ne publie que s’il porte la portée **Publier des torrents** (`upload` dans l’API) : case à cocher à la création, ou bouton **Autoriser la publication** à côté d’un jeton existant, dans Paramètres › Accès. Les jetons créés avant l’introduction de la portée ne l’ont pas : le bouton la leur ajoute sans changer le jeton.

La règle vaut pour tous les comptes, staff compris. Les jetons du staff qui existaient avant l’introduction de la portée l’ont reçue d’office (migration `0122`).

Le jeton se présente uniquement dans l’en-tête `Authorization: Bearer …`. Pour cette route, l’en-tête `X-Api-Token` et le paramètre `apikey` sont refusés. Le compte doit aussi détenir la permission `torrent.upload`.

## Vérifier le compte : `GET /api/v1/moi`

Avant de lancer un lot, un outil d’envoi peut vérifier que le compte a le droit de publier. Un compte neuf est « Nouveau membre » : il passe « Membre », et peut publier, après 48 heures d’ancienneté. `/api/v1/moi` renvoie, en plus du profil :

```json
{
  "role": { "name": "newcomer", "label": "Nouveau membre", "staff": false },
  "upload": {
    "allowed": false,
    "reason": "nouveau_membre",
    "message": "Votre compte est encore « Nouveau membre » : vous pourrez publier dans 1 j 23 h, le 04/12/2026 à 20:15, quand il passera « Membre ».",
    "available_at": "2026-12-04T20:15:00+01:00",
    "wait_seconds": 171000
  },
  "token_scopes": ["upload"],
  "token_can_upload": true
}
```

- `upload.allowed` : le compte peut publier maintenant.
- `upload.reason` : `nouveau_membre` (délai d’ancienneté), `compte_restreint` ou `permission_absente` ; `null` si la publication est permise.
- `available_at` et `wait_seconds` : quand la publication deviendra possible, seulement pour `nouveau_membre`.
- `token_scopes` : portées du jeton présenté.
- `token_can_upload` : ce jeton porte la portée `upload`. S’il vaut `false`, l’envoi répondra `403 portee_insuffisante`.
- `role.staff` : le grade fait partie de l’équipe du site.

Le passage « Membre » s’applique dès que le délai est écoulé, à la première requête suivante, sans attendre la tâche planifiée.



Chaque catégorie donne ce qu’il faut pour remplir le formulaire :

```json
{
  "items": [
    {
      "id": 3,
      "slug": "films",
      "name": "Films",
      "parent": null,
      "is_adult": false,
      "can_upload": true,
      "attributes": [
        {
          "id": 12,
          "slug": "qualite",
          "name": "Qualité",
          "required": true,
          "multiple": false,
          "field": "attributes[qualite][]",
          "options": [
            { "id": 41, "slug": "1080p", "name": "1080p" },
            { "id": 42, "slug": "2160p", "name": "2160p" }
          ]
        }
      ]
    }
  ]
}
```

- `id` est la valeur à envoyer dans `category_id`.
- `can_upload` indique si le porteur du jeton peut publier dans cette catégorie (permission `torrent.upload`, et catégorie non réservée).
- Chaque groupe marqué `required: true` doit recevoir une option. Un groupe `multiple: false` n’en accepte qu’une.
- On envoie l’`id` de l’option. Le champ indiqué par `field` (`attributes[slug][]`) convient, tout comme `attributes[]` : le serveur retrouve le groupe à partir de l’option.

Les identifiants ci-dessus sont des exemples : lisez-les sur l’instance visée.

## Envoyer : `POST /api/v1/torrents`

Requête `multipart/form-data`, une publication par appel.

| Champ | Obligatoire | Contenu |
|---|---|---|
| `torrent` | oui | le fichier `.torrent` |
| `category_id` | oui | `id` d’une catégorie où `can_upload` vaut `true` |
| `description` | oui | 20 à 20 000 caractères |
| `attributes[groupe][]` | selon la catégorie | `id` des options choisies |
| `title` | non | sinon, le nom porté par le `.torrent` |
| `tmdb_id`, `imdb_id`, `tvdb_id` | non | identifiants de fiche |
| `nfo` | non | fichier `.nfo` ; à défaut, une fiche est générée |
| `screenshots[]` | non | captures d’écran |
| `tmdb_lookup` | non | `1` pour que le site complète l’envoi avec la fiche TMDB (voir plus bas) |
| `tmdb_type` | non | `movie` ou `tv`, pour orienter la recherche TMDB |

## Fiche TMDB remplie par le site : `tmdb_lookup=1`

Avec `tmdb_lookup=1`, le site interroge TMDB avec sa propre clé, qui n’est jamais transmise au client. Il complète l’envoi comme le bouton « Utiliser cette correspondance » du formulaire web :

- la **description**, si le champ est vide ou absent : titre et année, titre original, synopsis, genres, réalisation ou création, acteurs principaux. Dans ce mode, `description` devient facultative ;
- `tmdb_id`, `imdb_id` et, pour une série, `tvdb_id`, s’ils sont vides ;
- le groupe d’attributs **Genre** de la catégorie, si le client n’en a coché aucun ;
- l’**affiche** et l’**image de fond**, ajoutées après les captures envoyées, dans la limite de captures par torrent.

Ce que le client envoie n’est jamais remplacé. Le titre publié reste celui du client, ou le nom du `.torrent`.

La recherche part du champ `title`, sinon du nom porté par le `.torrent`. Les balises de release (`1080p`, `MULTi`, groupe…) sont retirées et l’année sert de filtre. Le type, film ou série, vient de `tmdb_type`, sinon de la catégorie, sinon des fichiers du torrent. Si `tmdb_id` est fourni, la recherche est sautée et le site lit directement cette fiche (un film, sauf `tmdb_type=tv`). Un client qui a sa propre clé TMDB peut donc trouver l’œuvre lui-même et envoyer `tmdb_id` : il garde le choix de la fiche, et le site télécharge les images. Il peut aussi tout faire lui-même, sans `tmdb_lookup`, et envoyer l’affiche dans `screenshots[]`.

Chaque envoi en mode TMDB est plus long : plusieurs appels à TMDB et le téléchargement des images. Les réponses de TMDB sont gardées en cache 24 heures : une saison envoyée épisode par épisode ne déclenche qu’une seule recherche.

Limites, réglables dans `.env` :

- `API_TMDB_LOOKUPS_PER_HOUR` (300 par défaut) : fiches demandées par compte et par heure, cache compris ;
- `API_TMDB_CALLS_PER_MINUTE` (120 par défaut) : appels réels à TMDB par minute, tous comptes confondus, pour préserver la clé du site.

La limite de `API_UPLOAD_PER_MINUTE` envois par minute s’applique comme d’habitude : un envoi avec `tmdb_lookup=1` compte pour un.

Une fiche introuvable n’empêche pas la publication. La réponse contient toujours un objet `tmdb` :

```json
{
  "id": 124,
  "status": "pending",
  "warnings": [],
  "tmdb": {
    "status": "applied",
    "id": 603,
    "type": "movie",
    "title": "Matrix",
    "year": 1999,
    "imdb_id": "tt0133093",
    "filled": ["description", "tmdb_id", "imdb_id"],
    "genres": 2,
    "images": 2
  }
}
```

| `tmdb.status` | Signification |
|---|---|
| `applied` | fiche trouvée ; `filled` liste les champs complétés, `genres` et `images` ce qui a été ajouté |
| `not_found` | aucune fiche ne correspond |
| `not_applicable` | ni un film ni une série (musique, jeu, logiciel…) |
| `quota` | limite horaire du compte atteinte |
| `unavailable` | pas de clé TMDB sur le site, ou TMDB injoignable |

Hors `applied`, l’avertissement `tmdb_non_applique` est ajouté à `warnings`. Si la description était vide et qu’aucune fiche n’a été trouvée, l’envoi est refusé en `422 champs_invalides`, avec le même objet `tmdb` pour expliquer pourquoi. Le client peut alors renvoyer le fichier avec une description.

## Réponses

| Statut | `error` | Signification |
|---|---|---|
| `201` | – | `{"id": 123, "status": "pending" ou "active", "warnings": []}` |
| `401` | `jeton_manquant`, `jeton_invalide` | jeton absent, inconnu ou révoqué |
| `403` | `portee_insuffisante` | le jeton n’a pas la portée `upload` |
| `403` | `nouveau_membre` | compte encore « Nouveau membre » ; `available_at`, `wait_seconds` et `message` disent quand il pourra publier |
| `403` | `publication_interdite` | le compte ne peut pas publier (`reason`), ou pas dans cette catégorie |
| `404` | `envoi_api_desactive` | fonction désactivée sur l’instance |
| `409` | `torrent_en_double` | même `info_hash` déjà présent (voir plus bas) |
| `409` | `version_existante` | la place (œuvre, résolution, source, langue) est déjà prise par une autre version (voir « Places ») |
| `422` | `champs_invalides` | détail par champ dans `fields` |
| `422` | `envoi_invalide` | fichier illisible, attribut manquant, etc. (`message`) |
| `429` | `trop_de_publications` | limite par minute atteinte ; en-tête `Retry-After` |
| `429` | `trop_de_requetes` | limite générale de 5 000 requêtes par minute et par compte ; partagée entre ses jetons, en-tête Retry-After |

Un avertissement `captures_a_verifier`, `affiches_tmdb_a_verifier` ou `synchronisation_tracker_a_verifier` signale que la publication existe mais qu’une étape annexe a échoué : contrôlez la fiche plutôt que de renvoyer le fichier.

### Doublons

Un `409` décrit la publication existante :

```json
{
  "error": "torrent_en_double",
  "message": "Ce torrent existe déjà sur le site (même info_hash).",
  "info_hash": "0123456789abcdef0123456789abcdef01234567",
  "existing": { "id": 123, "title": "…", "status": "pending", "is_own": true }
}
```

`is_own: true` signifie que la publication existante vient du même compte. C’est le cas typique d’un envoi réussi dont la réponse s’est perdue (délai dépassé, `502` du proxy) : un outil d’envoi peut le compter comme publié, avec l’`id` fourni, plutôt que comme un échec.

### Versions déjà présentes : `GET /api/v1/torrents/existants`

Avant d'envoyer, un outil peut demander ce qui existe déjà pour une œuvre. Le jeton doit porter la portée `upload`.

```
GET /api/v1/torrents/existants?tmdb_id=1234&tmdb_type=movie
```

`tmdb_id` est obligatoire (`422 tmdb_id_requis` sinon) ; `tmdb_type` vaut `movie` ou `tv`. La réponse liste les publications en ligne et en attente de cette fiche, sans leur auteur. `attributes` donne les identifiants internes des valeurs, `labels` leurs noms lisibles :

```json
{
  "tmdb_id": 1234,
  "tmdb_type": "movie",
  "versions": [
    {
      "id": 123, "title": "…", "status": "active", "size_bytes": 1950000000, "seeders": 4,
      "created_at": "2026-12-13 10:00:00",
      "attributes": { "resolution": ["1080p"], "source": ["bluray"], "langue-audio": ["francais"] },
      "labels": { "resolution": ["1080p"], "source": ["Blu-ray"], "langue-audio": ["Français"] }
    }
  ]
}
```

Cette liste sert à montrer ce qui existe avant d'envoyer, et à prévoir les places prises (voir « Places »). Indépendamment du refus, quand un dépôt en attente ressemble à une version déjà présente (même résolution, source, codec vidéo, dynamique et langue audio, et même saison pour une série), les détenteurs de `torrent.validate` reçoivent une alerte « doublon possible ».

### Places

Une œuvre ne porte qu'une version par **place** : sa fiche TMDB (et, pour une série, son découpage `S01` ou `S01E02` lu dans le titre) avec une `resolution`, une `source` et une `langue-audio`. Le codec vidéo et la dynamique n'en font pas partie. Les langues se recoupent : un dépôt MULTi prend la place d'un VFF s'il en contient un. Les publications en ligne et en attente tiennent leur place ; une publication retirée ou refusée la libère.

Quand la place est prise, l'envoi est refusé pour tous les comptes, staff compris :

```json
{
  "error": "version_existante",
  "message": "Cette version existe déjà sur Veldra : « … » (fiche n° 123). …",
  "existing": { "id": 123, "title": "…", "status": "active" }
}
```

Rien n'est refusé sans fiche TMDB, ni quand la résolution, la source ou la langue manque au dépôt, ni pour une fiche reprise sans ces attributs. Le fichier est neuf (ce n'est pas un `torrent_en_double`) : un outil d'envoi doit compter la ligne comme refusée, sans la réessayer, et montrer `existing` à l'utilisateur. Pour le savoir avant d'envoyer, comparer la résolution, la source et la langue du fichier aux `attributes` de `GET /api/v1/torrents/existants`.

## Vérifications avant ouverture

Sur une instance de test : jeton sans portée refusé, détails obligatoires, envoi complet avec NFO et capture, doublon, limite par minute, file de modération et enregistrement auprès du tracker. Aucune modification du logiciel tracker n’est requise.
