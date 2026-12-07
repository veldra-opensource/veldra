# API de l'application mobile

Préfixe : `/api/mobile/v1`. Toutes les réponses sont en JSON, erreurs comprises
(`{"error": "code", "message": "texte lisible"}`). Envoyer
`Accept: application/json`.

## Authentification

### `POST /connexion`

Corps (JSON ou formulaire) :

| Champ | Obligatoire | Description |
|---|---|---|
| `username` | oui | Pseudo |
| `password` | oui | Mot de passe |
| `device` | non | Nom affiché de l'appareil (60 caractères au plus) |

Réponses :

- `200` : `{"token": "veldra_m_…", "expires_at": "AAAA-MM-JJ HH:MM:SS", "user": {…}}`
- `401 identifiants_incorrects` : un seul message, que le pseudo ou le mot de passe soit faux
- `422` : champ manquant ou mal formé (`errors` détaille)
- `429 trop_de_tentatives` (avec `retry_after` en secondes) ou `429 trop_de_connexions`
- `503 maintenance` ou `503 mobile_desactive`

Les limites sont celles du formulaire web (`LoginThrottle`, `LoginSuccessLimit`),
partagées avec lui : les échecs sur le site et dans l’application comptent ensemble.

### Jeton de session

Toutes les autres routes exigent `Authorization: Bearer veldra_m_…`. Le jeton
n'est accepté nulle part ailleurs (ni dans l'URL, ni dans un autre en-tête).
Aucun cookie ni jeton CSRF n'est utilisé : une page tierce ne peut pas fixer
cet en-tête à la place de l'application.

- Seule l'empreinte SHA-256 du jeton est stockée (`mobile_sessions`).
- Aucune adresse IP ni date de dernière utilisation n'est enregistrée.
- Cinq appareils au plus par compte ; au-delà, le plus ancien est déconnecté.
- Limite : 240 requêtes par minute et par compte (`429 trop_de_requetes`).
- `401 session_invalide` : jeton inconnu, expiré ou révoqué — se reconnecter.

| Méthode | Route | Rôle |
|---|---|---|
| GET | `/moi` | Profil du compte |
| POST | `/deconnexion` | Révoque le jeton présenté |
| GET | `/sessions` | Appareils connectés (`current` marque celui-ci) |
| POST | `/sessions/{id}/revoquer` | Déconnecte un appareil |

## Chat

Mêmes règles que le panneau du site (`ChatService`) : droits, silence,
anti-flood, 500 caractères, mentions.

| Méthode | Route | Paramètres |
|---|---|---|
| GET | `/chat/salons` | — |
| GET | `/chat/{salon}/messages` | `after`, `before`, `ids` (ids affichés, séparés par des virgules) |
| POST | `/chat/{salon}` | `content` |
| POST | `/chat/messages/{id}/reaction` | `emoji` |
| POST | `/chat/messages/{id}/supprimer` | — |
| POST | `/chat/messages/{id}/signaler` | `reason` |
| POST | `/chat/membres/{id}/silence` | `hours` (modérateurs) |
| POST | `/chat/membres/{id}/silence/lever` | — (modérateurs) |

## Accueil, catalogue, favoris

Permissions identiques au site : `torrent.view` pour lire, `torrent.comment`
pour commenter, `torrent.download` pour le `.torrent`.

| Méthode | Route | Rôle |
|---|---|---|
| GET | `/accueil` | Dernières sorties, exclusivités, messages non lus, 5 dernières conversations |
| GET | `/torrents` | Recherche : `q`, `categorie`, `freeleech=1`, `exclusif=1`, `tri` (`recent`, `seeders`, `leechers`, `size`, `name`), `seedeurs_min`, `page` |
| GET | `/torrents/{id}` | Fiche : description (`description_html`), attributs, fichiers, captures, commentaires (`page`) |
| POST | `/torrents/{id}/favori` | Ajoute ou retire des favoris (`favorite` dit l'état final) |
| POST | `/torrents/{id}/commentaires` | `content` |
| POST | `/torrents/{id}/commentaires/{commentId}/reponse` | `content` |
| POST | `/torrents/{id}/commentaires/{commentId}/vote` | — (bascule ; pas sur son propre commentaire) |
| GET | `/torrents/{id}/nfo` | NFO du torrent |
| GET | `/categories` | Catégories (slug, nom, profondeur, nombre de torrents) |
| GET | `/torrents/{id}/fichier` | Le `.torrent` avec la clé du membre |
| GET | `/captures/{fichier}` | Capture ou affiche (WebP), avec le jeton |
| GET | `/favoris` | Favoris paginés |

Les champs `*_html` contiennent le HTML que le site affiche déjà, produit et
assaini par ses moteurs de rendu.

## Messagerie privée

Permission `message.send`. Même limite d'envoi que le site, compteur partagé.

| Méthode | Route | Paramètres |
|---|---|---|
| GET | `/messages` | `page`, `archives=1` |
| POST | `/messages` | `recipients` (pseudos séparés par des virgules), `subject`, `content` |
| GET | `/messages/{id}` | `page` (par défaut la dernière) ; marque le fil comme lu |
| POST | `/messages/{id}/repondre` | `content` |

## Forum

Permissions `forum.view`, `forum.reply`, `forum.create_topic`, `forum.delete`,
`forum.moderate`, vérifiées à chaque appel. Un message n'est accepté que s'il
appartient au sujet de l'URL.

| Méthode | Route | Paramètres |
|---|---|---|
| GET | `/forum` | — |
| GET | `/forum/{slug}` | `page` |
| POST | `/forum/{slug}/sujets` | `title`, `content` |
| GET | `/forum/sujets/{id}` | `page` (`0` = dernière page) |
| POST | `/forum/sujets/{id}/repondre` | `content` |
| POST | `/forum/sujets/{id}/messages/{postId}/aime` | — |
| GET | `/forum/recherche` | `q`, `page` |
| POST | `/forum/sujets/{id}/messages/{postId}/modifier` | `content` (auteur dans le délai, ou modérateur) |
| POST | `/forum/sujets/{id}/messages/{postId}/supprimer` | — (`forum.delete`) |
| POST | `/forum/sujets/{id}/messages/{postId}/solution` | — |
| POST | `/forum/sujets/{id}/suivre` | — |
| POST | `/forum/sujets/{id}/epingler`, `/verrouiller`, `/supprimer` | — (`forum.moderate`) |
| POST | `/forum/sujets/{id}/deplacer` | `forum` (slug cible, `forum.moderate`) |

## Mini-jeux et bonus mobile

| Méthode | Route | Paramètres |
|---|---|---|
| GET | `/jeux` | Catalogue, solde, bonus mobile, parties Mines/Tower en cours |
| POST | `/jeux/jouer` | `game`, `choice` (mêmes valeurs que sur le site) |
| POST | `/jeux/{mines,tower}/reveler` | `game_id`, `position` |
| POST | `/jeux/{mines,tower}/encaisser` | `game_id` |

Une partie refusée (solde, choix invalide, suspension) répond `422` avec
`ok: false` et le message du site.

**Bonus mobile — seconde chance.** Quand une partie instantanée jouée par
l'application est entièrement perdue (gain nul), le serveur la rejoue une
seule fois avec une probabilité b. Le second tirage est définitif, et rien
n'est débité deux fois : la première partie est abandonnée avant tout
mouvement de points. La réponse porte alors `data.mobile_second_chance: true`.

- Effet pour une chance de gain p : p' = p + (1 − p) × b × p.
- b vaut `games.mobile_second_chance_percent` % (10 % par défaut, 50 % au
  plus), **plafonné jeu par jeu** pour que le retour théorique, bonus compris,
  reste sous 97 % : RTP_max × (1 + b) ≤ 0,97 (table `MobileGameBonus::WORST_RTP`).
  Pile ou face reçoit ainsi 5 % (50 % → 51,25 % de gain), la machine à sous
  10 %. `GET /jeux` donne la valeur effective de chaque jeu (`mobile_bonus.per_game`).
- Sans seconde chance : les jeux où le joueur choisit son multiplicateur
  (crash, limbo, dice over/under), ceux dont le RTP est déjà proche ou
  au-dessus de 100 %, le jackpot (cagnotte commune) et les parties en
  plusieurs coups (mines, tower).
- Le bonus est décidé par le serveur (`MobileGameBonus`, `GameService::play(…, mobile: true)`)
  d'après la seule authentification par session mobile. L'application ne
  transmet aucune probabilité ; la modifier ne change rien.

## Réglages (administration → paramètres)

| Clé | Défaut | Effet |
|---|---|---|
| `games.mobile_second_chance_percent` | 10 | Bonus de seconde chance des jeux joués depuis l'application (0 à 50, plafonné par jeu) |

Groupe « mobile » :

| Clé | Défaut | Effet |
|---|---|---|
| `mobile.enabled` | 1 | Autorise la connexion et l'usage de l'application |
| `mobile.session_days` | 30 | Durée de vie d'un jeton de session (1 à 365) |

## Administration

Le code de l'application est public : la sécurité de l'administration repose
entièrement sur le serveur. Chaque route ci-dessous vérifie, à chaque appel :

1. un jeton de session mobile valide (`AuthenticateMobileSession`) ;
2. la **permission exacte** que le site exige pour la même action
   (`MobileGuard::requireAdmin`), relue en base à chaque requête : un retrait
   de droit prend effet immédiatement ;
3. une **ressaisie du code de double authentification** (TOTP à six chiffres, champ `code`) de moins de 15 minutes, propre à cette
   session (`mobile_sessions.elevated_until`). Sans elle : `428`. C'est plus
   strict que le site (12 h, et seulement pour les permissions sensibles).

Après 5 codes faux en 15 minutes, la session mobile est fermée (`401`).
Les réponses passent par `MobileAdminPresenter`, qui retire toute clé pouvant
porter un secret (empreintes, passkey, jetons, adresses).

Exclus volontairement de l'application : console du propriétaire (terminal,
MySQL), maintenance, déploiement, suppression définitive de compte.

| Méthode | Route | Permission |
|---|---|---|
| GET | `/admin` | un droit d'équipe ; modules accessibles et compteurs |
| POST | `/admin/verifier` | `code` (TOTP) ; ouvre l'administration 15 minutes. `403 totp_requis` si le compte n'a pas activé la double authentification sur le site |
| POST | `/connexion-web/approuver` | `code` (contenu du QR `veldra-web:…` affiché par le site), et `number` (nombre à deux chiffres affiché sur la page, exigé quand le site active `PHONE_LOGIN_NUMBER_MATCH`) ; `403 fonction_desactivee` si le membre n'a pas activé la fonction, `422 code_invalide` si expiré ou déjà utilisé |
| POST | `/admin/verrouiller` | referme l'administration |
| GET / POST | `/admin/torrents`, `/admin/torrents/{id}/valider`, `/refuser` (`reason`) | `torrent.validate` |
| GET | `/admin/torrents/{id}` : fiche d’un torrent **en attente** (description, NFO, attributs, étiquettes, captures, TMDB/IMDb/TVDB, fichiers, chemin de catégorie, auteur toujours nommé) | `torrent.validate` |
| GET | `/admin/signalements` (`statut`, `page`), `/admin/signalements/{id}` | `moderation.view_reports` |
| POST | `/admin/signalements/{id}/cloturer` (`decision` handled/rejected, `resolution`) | `moderation.handle_reports` |
| POST | `/admin/signalements/{id}/notes` (`note`) | `moderation.notes` |
| GET / POST | `/admin/avertissements` (`username`, `level`, `reason`, `expires_at`), `/admin/avertissements/{id}/lever` | `moderation.warn` |
| GET | `/admin/membres` (`q`, `etat`, `page`), `/admin/membres/{id}` | `admin.access` |
| POST | `/admin/membres/{id}/restriction` (`level`, `reason`) | `user.restrict` |
| POST | `/admin/membres/{id}/role` (`role_id`) | `user.manage_roles` |
| POST | `/admin/membres/{id}/module` (`module`, `action` ban/unban, `reason`) | `admin.access` |
| POST | `/admin/membres/{id}/notes` (`note`) | `admin.access` |
| GET / POST | `/admin/chat` (`after` / `content`), `/admin/chat/{id}/supprimer` | `staff.chat` |
| GET / POST | `/admin/annonces`, `/admin/annonces/{id}/basculer` (`action`), `/supprimer` | `admin.announcements` |
| GET / POST | `/admin/parametres` (`reglages[clé]`) | `admin.settings` |

## Notifications

L'application vérifie elle-même, en arrière-plan (au plus toutes les 15 minutes
sur Android) et à chaque ouverture, puis affiche des notifications locales.
Aucun service tiers (Firebase…) ne reçoit leur contenu ; le serveur ne garde
aucune trace de ces passages. Le choix des alertes (messages, mentions, sujets
suivis, tout le forum, file de modération) se règle dans l'application.

| Méthode | Route | Rôle |
|---|---|---|
| GET | `/notifications` | Notifications du site, paginées, et nombre de non lues |
| POST | `/notifications/{id}/lu`, `/notifications/tout-lu` | Marquer comme lu |
| GET | `/notifications/nouvelles` | `depuis` (repère `server_time` du passage précédent), `forum_apres` (dernier message vu), `forum_tout=1` |

`/notifications/nouvelles` renvoie : `server_time`, les notifications non lues
apparues depuis `depuis` (aucune au premier passage), les conversations non
lues, pour le staff les compteurs `pending_torrents` / `open_reports`, et avec
`forum_tout=1` les nouveaux messages de tout le forum (hors les siens) après
`forum_apres`, avec `latest_post_id` comme prochain repère.

## Connexion par QR code

Sur le site, **Paramètres → Accès**, section « Se connecter avec mon QR code » :
le membre confirme son mot de passe et obtient un QR code (contenu
`veldra-qr:` suivi de 256 bits aléatoires), généré sans service tiers
(`Support\QrCode`). Il ne sert qu'une fois, expire en 2 minutes, et un nouveau
code annule le précédent. Seule son empreinte est stockée (`mobile_qr_logins`).

| Méthode | Route | Rôle |
|---|---|---|
| POST | `/connexion/qr/apercu` | `code` → `username`, sans consommer le code (l'application fait confirmer le compte) |
| POST | `/connexion/qr` | `code`, `device` → même réponse que `/connexion` |

Les codes faux comptent dans la limite par origine de la connexion classique
(`LoginThrottle`) : un balayage est bloqué comme une attaque sur les mots de passe.

## Hit & Run et suivi du seed

| Méthode | Route | Rôle |
|---|---|---|
| GET | `/hit-and-run` | `scope` (`all` par défaut, ou `infractions`), `page` : obligations du membre, statistiques, règles (`required_hours`, `grace_days`) ; les lignes en cours portent `seed_state` (`seeding`, `waiting`, `unknown`) et `seedtime_remaining_seconds`, relevés en direct auprès du tracker |

## Compléments de parité (forum, messagerie, signalements)

| Méthode | Route | Rôle |
|---|---|---|
| POST | `/forum/sujets/{id}/messages/{postId}/reaction` | `reaction` : `like`, `helpful` ou `thanks` (bascule ; pas sur son propre message) |
| POST | `/messages/{id}/messages/{messageId}/modifier` | `content` : corriger son message |
| GET | `/messages/recherche` | `q` |
| POST | `/messages/{id}/{action}` | `epingler` (`etat=off` pour retirer), `non-lu`, `archiver`, `desarchiver`, `quitter`, `renommer` (`subject`), `ajouter` (`username`), `retirer` / `transferer` (`user_id`) |
| GET / POST | `/signaler` | motifs ; puis `type` (`forum_post`, `forum_topic`, `message`, `user`, `torrent_comment`), `id`, `reason`, `details` |

Les sujets indiquent `can_mark_solution` (auteur du sujet ou modérateur) et
chaque message `reactions` (`like`, `helpful`, `thanks` : nombre et choix du
membre) et `own`. Les fils de messages privés indiquent `owner`,
`participants` et, par message, `can_edit`.

## Roue de la fortune (exclusive à l'application)

| Méthode | Chemin | Rôle |
|---|---|---|
| GET | `/roue` | `available`, `seconds_left` (avant le prochain tour), `streak` (jours d'affilée), `spins`, `prizes` (cases et probabilités en %) |
| POST | `/roue/tourner` | Tourne : `index` (case gagnée), `prize`, `message`, `achievements` (succès obtenus), `balance`, `wheel` (nouvel état). 429 si déjà tournée aujourd'hui |

Un tour gratuit par compte et par jour (date de la base de données). La réservation du tour est atomique (`MobileWheelRepository::claimToday`), le tirage utilise `random_int` et le barème est public (`MobileWheelService::PRIZES`) :

| Gain | Probabilité |
|---|---|
| 5 points | 38 % |
| 10 points | 25 % |
| 25 points | 15 % |
| 50 points | 6 % |
| 100 points | 2 % |
| 1 Go d'upload crédité | 10 % |
| 5 Go d'upload crédité | 3 % |
| Freeleech personnel 24 h | 1 % |

Gain moyen d'un tour : environ 18 points (upload au tarif de la boutique, freeleech au prix d'une journée), moins qu'une journée de seed d'un seul torrent. Les comptes sanctionnés ou en lecture seule n'y ont pas accès. Réglage : `mobile.wheel_enabled`. Aucun historique des gains n'est gardé : une ligne par membre (dernier jour, série, nombre de tours).

## Succès de l'application

| Méthode | Chemin | Rôle |
|---|---|---|
| GET | `/succes` | Succès exclusifs à l'application : `slug`, `name`, `description`, `color`, `owned`, `awarded_at` |

Ce sont des badges du site (visibles sur le profil), sans règle automatique : seul `MobileAchievementService` les décerne, après avoir constaté le fait côté serveur. Aucune route ne permet d'en réclamer un.

| Succès | Condition |
|---|---|
| Dans la poche | Se connecter depuis l'application |
| Sans clavier | Se connecter par QR code |
| Réactif | Poser 10 réactions dans le chat depuis l'application |
| Premier tour | Tourner la roue une première fois |
| Fidèle au poste | Tourner la roue 7 jours d'affilée |
| Coup de chance | Gagner le freeleech 24 h à la roue |
| Deuxième souffle | Gagner une partie grâce à la seconde chance mobile |

Les réponses de `/chat/messages/{id}/reaction` et des jeux portent un champ `achievements` (noms des succès tout juste obtenus) pour que l'application les annonce.

## Rapport de bug

| Méthode | Chemin | Rôle |
|---|---|---|
| GET | `/rapport-bug` | `enabled` et limites |
| POST | `/rapport-bug` | `title`, `description`, `steps`, `app_version`, `platform`, `device`, `screen`, `log` → 201 `{number, url}` |

Le serveur crée une issue publique sur le dépôt de l'application avec son propre jeton (`GITHUB_BUG_REPORT_TOKEN`, droits « Issues » sur ce seul dépôt) : aucun jeton n'est dans l'application. L'issue ne contient ni pseudo ni identifiant ; adresses IP, e-mails, passkeys, jetons et paramètres de liens sont masqués côté serveur. Limite : 3 rapports par heure et 8 par jour et par compte. Rien n'est conservé sur le site.
