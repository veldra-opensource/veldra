# Déploiement en conteneur — Veldra

Ce document décrit tout ce qu'il faut pour faire tourner Veldra hors du
poste de développement, **base MySQL/MariaDB exclue** (supposée fournie).

Deux services distincts, deux bases, deux cycles de vie (ARCHITECTURE.md) :

| Service | Racine web | Port | Base |
|---|---|---|---|
| Site web | `public/` | 80/443 | `atlas_web` |
| Tracker | `tracker/public/` | 8080 | `atlas_tracker` |

Le tracker doit survivre à l'arrêt du site : ne jamais les faire dépendre l'un
de l'autre au démarrage, ni les mettre dans le même conteneur avec un point
d'entrée commun.

---

## 1. Runtime PHP

**PHP 8.3 minimum** (cible 8.4). Le code n'utilise aucune syntaxe exclusive à
8.4 — 8.3 et 8.4 conviennent tous deux.

### Extensions obligatoires

| Extension | Pourquoi |
|---|---|
| `pdo`, `pdo_mysql` | Tout l'accès aux données |
| `mbstring` | Environ 300 appels `mb_*` (titres, pseudos, Markdown) |
| `json` | API interne, API v1, préférences |
| `curl` | `HttpClient` — appels site → tracker, correspondances TMDB |
| `gd` **avec support WebP** | `ImageOptimizer` : avatars, bannières, pièces jointes, captures. Sans `imagewebp`, tout dépôt d'image est refusé |
| `fileinfo` | Vérification du type réel des fichiers déposés |
| `session` | Sessions fichier |
| `iconv` | Repli de translittération |
| `zlib` | Compression des sauvegardes |
| `sodium` | Déclarée dans `composer.json` |
| `exif` | Lecture des métadonnées d'image avant réencodage |

Le tracker n'a besoin que de `pdo_mysql`, `json` et `hash` — mais on installe la
même image des deux côtés, c'est plus simple à maintenir.

Recommandé en production : **OPcache** activé (`opcache.enable=1`,
`opcache.validate_timestamps=0` avec purge au déploiement).

### Réglages `php.ini`

```ini
; Le plus gros dépôt accepté est de 8 Mo (captures, pièces jointes).
; La marge couvre l'encodage multipart.
upload_max_filesize = 12M
post_max_size = 16M
max_file_uploads = 12

memory_limit = 256M
max_execution_time = 30

expose_php = Off
display_errors = Off
log_errors = On

; Les sessions vivent dans storage/sessions ; le ramasse-miettes de PHP est
; probabiliste, la tâche session-purge s'en charge de façon déterministe.
session.gc_probability = 0
date.timezone = Europe/Paris
```

### Fuseau horaire MySQL

`date.timezone = Europe/Paris` côté PHP ne suffit pas : si MySQL écrit ses
`NOW()`/`CURRENT_TIMESTAMP` dans un autre fuseau (souvent UTC par défaut sur
une install fraîche), les dates lues en base et réinterprétées par PHP
(`relative_time()`, `app/Helpers/functions.php`) se retrouvent décalées —
typiquement +2h en heure d'été, un « il y a 2 h » pour un sujet qui vient
d'être posté.

À vérifier après toute nouvelle installation de MySQL :

```sql
SELECT NOW(), @@global.time_zone;
```

Si l'heure retournée ne correspond pas à l'heure locale de Paris, charger les
tables de fuseaux nommés (une fois, si `CONVERT_TZ(...)` renvoie `NULL`) puis
fixer le fuseau par défaut :

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql -u root mysql
```

```ini
# /etc/mysql/conf.d/timezone.cnf
[mysqld]
default-time-zone = 'Europe/Paris'
```

Puis `systemctl restart mysql`. Ce réglage vit dans la config MySQL du
serveur, pas dans le dépôt — à refaire sur chaque nouvelle machine.

### Paquets système

`bin/backup` sort du shell : il lui faut **`mysqldump`** (client MySQL/MariaDB),
`tar` et `gzip` dans le conteneur qui exécute le cron. Rien d'autre du site
n'appelle de commande externe.

---

## 2. Dépendances applicatives

```bash
composer install --no-dev --optimize-autoloader --classmap-authoritative
```

Le projet n'a **aucune dépendance de production** : `vendor/` ne contient que
l'autoloader. `phpunit` est en `require-dev` et ne sert pas — les suites de
tests ont leurs propres lanceurs (`tests/run.php`, `tracker/tests/run.php`).

Aucune étape Node : le CSS et le JS de `public/assets/` sont écrits à la main,
il n'y a rien à compiler.

Le tracker n'a pas de `composer.json` : il utilise son autoloader maison
(`tracker/src/Support/Autoload.php`). Rien à installer.

---

## 3. Arborescence inscriptible

Ces répertoires doivent exister et appartenir à l'utilisateur qui exécute PHP :

```
storage/
├── cache/              cache fichier (permissions, réglages)
├── logs/               journaux techniques uniquement
├── sessions/           sessions PHP
├── backups/            archives — JAMAIS servi par le web
└── uploads/
    ├── avatar/         servi en statique par le serveur web
    ├── banner/         servi en statique par le serveur web
    ├── forum/          servi par PHP, compte requis
    ├── messages/       servi par PHP, compte requis
    └── torrents/       servi par PHP, compte requis

tracker/storage/        verrou d'entretien
```

```bash
mkdir -p storage/{cache,logs,sessions,backups} \
         storage/uploads/{avatar,banner,forum,messages,torrents} \
         tracker/storage
chown -R www-data:www-data storage tracker/storage
chmod -R 750 storage tracker/storage
```

Le reste du dépôt peut rester en lecture seule — c'est même souhaitable.

---

## 4. Serveur web

**Seul `public/` est exposé.** Le code, la configuration et le stockage
restent hors racine web (SECURITY.md).

### Piège principal : les avatars et bannières

Les cinq répertoires d'upload ne se servent pas de la même façon, et les
confondre crée soit des images cassées, soit une fuite :

- `/uploads/avatar/*` et `/uploads/banner/*` n'ont **aucune route PHP**. La
  colonne en base contient directement l'URL publique. Le serveur web doit les
  servir en statique depuis `storage/uploads/` — sinon aucun avatar ne
  s'affiche.
- `/uploads/forum/*`, `/uploads/messages/*` et `/uploads/torrents/*` passent
  **obligatoirement par PHP**, qui vérifie le compte et l'existence en base
  avant de diffuser. Les aliaser en statique exposerait les pièces jointes des
  messages privés à quiconque connaît le nom du fichier.

### nginx (site)

```nginx
server {
    listen 443 ssl http2;
    server_name veldra.cc;
    root /var/www/veldra/public;
    index index.php;

    client_max_body_size 16M;

    # Avatars et bannières : statiques, publics par nature.
    location ^~ /uploads/avatar/ {
        alias /var/www/veldra/storage/uploads/avatar/;
        access_log off;
        expires 30d;
    }
    location ^~ /uploads/banner/ {
        alias /var/www/veldra/storage/uploads/banner/;
        access_log off;
        expires 30d;
    }

    # Tout le reste, y compris /uploads/forum, /uploads/messages et
    # /uploads/torrents, passe par l'application.
    location / {
        try_files $uri /index.php$is_args$args;
    }

    location ~ ^/index\.php$ {
        include fastcgi_params;
        fastcgi_pass php:9000;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_hide_header X-Powered-By;
    }

    # Aucun autre .php n'est un point d'entrée.
    location ~ \.php$ { return 404; }

    location ~ /\.  { deny all; }

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy no-referrer always;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
}
```

### nginx (tracker)

```nginx
server {
    listen 8080;
    server_name tracker.veldra.cc;
    root /var/www/veldra/tracker/public;

    # Le tracker ne sert que du bencode et du JSON : pas de fichier statique.
    location / {
        include fastcgi_params;
        fastcgi_pass php:9000;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    }
}
```

`/announce` et `/scrape` doivent être joignables par les clients BitTorrent.
`/api/internal/*` ne doit être joignable **que** depuis le site : il est protégé
par clé (`X-Api-Key`, 401 sans elle), mais le restreindre au réseau interne est
une seconde barrière qui ne coûte rien.

`public/router.php` et `tracker/public/router.php` ne servent qu'au serveur
intégré de PHP en développement. Derrière nginx ou Apache, ils sont ignorés.

---

## 5. Configuration

Deux fichiers `.env` **distincts**, jamais partagés : `/.env` et
`/tracker/.env`. Les copier depuis les `.env.example` correspondants.

### Site — valeurs à ne pas laisser par défaut

```ini
APP_ENV=production
APP_DEBUG=false                 # true divulguerait les traces d'erreur
APP_URL=https://veldra.cc
APP_KEY=<32 octets aléatoires>  # sale la limitation des tentatives de connexion
APP_TIMEZONE=Europe/Paris

DB_HOST=<hôte mysql>
DB_PORT=3306
DB_DATABASE=atlas_web
DB_USERNAME=atlas_app
DB_PASSWORD=<…>
DB_MIGRATION_USERNAME=atlas_migrator
DB_MIGRATION_PASSWORD=<…>

SESSION_SECURE=true             # obligatoire en production / HTTPS ; false seulement en développement HTTP
SESSION_SAMESITE=Strict

TRACKER_API_URL=http://tracker:8080
TRACKER_API_KEY=<>= 32 caractères, identique des deux côtés>
TRACKER_ANNOUNCE_URLS="https://tracker.veldra.cc/announce"

BACKUP_RETENTION_DAYS=14
TMDB_API_KEY=                   # facultatif : repli sur TVMaze et iTunes
```

Génération des secrets :

```bash
openssl rand -hex 32
```

### Tracker

```ini
DB_DATABASE=atlas_tracker
DB_USERNAME=atlas_tracker_app
DB_PASSWORD=<…>
DB_MIGRATION_USERNAME=atlas_tracker_migrator
DB_MIGRATION_PASSWORD=<…>
TRACKER_API_KEY=<la même que côté site>
PEER_EXPIRE_SECONDS=2700
```

Les deux `.env` doivent être en `0640`, hors racine web, jamais dans l'image :
montés en secret ou en volume.

---

## 6. Comptes de base de données

Quatre comptes, deux par base — le principe de moindre privilège de SECURITY.md.
Le compte applicatif n'a **aucun droit DDL** : une injection réussie ne pourrait
pas modifier le schéma.

```sql
CREATE USER 'atlas_app'@'%' IDENTIFIED BY '…';
GRANT SELECT, INSERT, UPDATE, DELETE ON atlas_web.* TO 'atlas_app'@'%';

CREATE USER 'atlas_migrator'@'%' IDENTIFIED BY '…';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER
  ON atlas_web.* TO 'atlas_migrator'@'%';

CREATE USER 'atlas_tracker_app'@'%' IDENTIFIED BY '…';
GRANT SELECT, INSERT, UPDATE, DELETE ON atlas_tracker.* TO 'atlas_tracker_app'@'%';

CREATE USER 'atlas_tracker_migrator'@'%' IDENTIFIED BY '…';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER
  ON atlas_tracker.* TO 'atlas_tracker_migrator'@'%';
```

Restreindre `'%'` au réseau du conteneur applicatif.

**Note pour les restaurations :** `atlas_migrator` n'a de droits que sur
`atlas_web`. Restaurer une sauvegarde dans une base de contrôle demande un
compte plus large — le prévoir avant d'en avoir besoin.

Les deux bases doivent être en `utf8mb4` / `utf8mb4_unicode_ci`.

### Reprise des fiches de l'ancien site (facultatif)

La page `/migration/completer` lit deux autres bases, sur leurs propres
connexions (`config/database.php` : `legacy` et `migration_registry`), jamais
`atlas_web`. Elle reste introuvable tant que `MIGRATION_DEFERRED_ENABLED` n'est
pas vrai, puis réservée aux administrateurs tant que
`MIGRATION_DEFERRED_ADMIN_ONLY` n'est pas explicitement `false` ou `0`.

| Variable | Rôle |
|---|---|
| `MIGRATION_DEFERRED_ENABLED` | active la page (faux par défaut) |
| `MIGRATION_DEFERRED_ADMIN_ONLY` | vrai par défaut ; `false` ou `0` ouvre aux membres |
| `LEGACY_DB_HOST`, `_PORT`, `_DATABASE`, `_USERNAME`, `_PASSWORD` | ancienne base |
| `MIGRATION_DB_HOST`, `_PORT`, `_DATABASE`, `_USERNAME`, `_PASSWORD` | registre partagé |
| `LEGACY_TORRENTS_PATH`, `LEGACY_IMAGES_PATH` | fichiers `.torrent` et images gardés |
| `LEGACY_MIGRATION_BATCH` | fiches par appel (3 par défaut) |

Droits minimaux : `SELECT` sur `torrents` et `migration_torrents_disponibles`
pour l'ancienne base ; sur le registre, `SELECT` sur les deux tables,
`DELETE` sur `migration_pending_torrents` et `UPDATE` sur `account_migrations`.

---

## 7. Premier démarrage, dans l'ordre

```bash
# 1. Schéma et données de référence — site
php database/migrate.php
php database/migrate.php --seed

# 2. Schéma — tracker (service indépendant)
php tracker/bin/migrate.php

# 3. Rattrapage site → tracker : pousse les comptes, les torrents en ligne
#    ou en attente et la politique en cours. À rejouer sans risque, c'est
#    idempotent. Code de sortie 1 si le tracker a refusé des torrents.
php bin/sync-tracker
```

`--seed` crée les rôles, les permissions, les catégories, les badges et les
forums. Il est rejouable : il respecte les rôles marqués « sur-mesure » depuis
l'administration et ne les écrase pas.

Le seeder de démonstration `0010_torrents_seeder` insère dix torrents d'exemple
directement en base, **sans les pousser au tracker** — d'où le `sync-tracker`
de l'étape 3. En production sans jeu de démonstration, l'étape reste utile
après toute restauration.

---

## 8. Tâches planifiées

**Deux crons distincts**, un par service. Sans eux, le site fonctionne mais ne
vit pas : pas de points bonus, pas de promotions, pas d'expiration des
avertissements, et le tracker garde ses pairs — donc leurs adresses IP —
indéfiniment.

### Site

```cron
* * * * *  cd /var/www/veldra && php bin/cron >> storage/logs/cron.log 2>&1
30 4 * * * cd /var/www/veldra && php bin/backup >> storage/logs/backup.log 2>&1
```

Un seul point d'entrée chaque minute ; le planificateur décide quelles tâches
lancer selon leur intervalle, avec un verrou par tâche. Liste complète dans
`app/Core/Scheduler/TaskCatalog.php`, dont : reprise des torrents que le
tracker n'a pas confirmés (`tracker-retry`, toutes les 5 minutes),
vérification que le tracker connaît bien les torrents du site et
réenregistrement de ceux qu'il a perdus (`tracker-reconcile`, toutes les
10 minutes : publications en attente à chaque passe, catalogue en ligne par
lots),
statistiques du tracker et points bonus, recopie des seeders/leechers sur les
torrents (`torrent-swarm`, toutes les 10 minutes), expiration des avertissements, relevé
des torrents publics, historique et sauvetage des essaims, alertes de ratio,
promotions, purge des pièces jointes orphelines, purge des sessions,
resynchronisation des compteurs du forum.
Le rattrapage TMDB (`tmdb-backfill`, toutes les 10 minutes, 10 publications par
passe) note chaque publication examinée sans résultat (`tmdb_checked_at`) : elle
est reprise après 30 jours (7 pour une affiche ou des genres), pour ne pas bloquer les suivantes.
Le rattrapage pose aussi les genres TMDB, comme le formulaire d'envoi, sur les
publications qui ont une fiche et aucun genre ; un genre déjà choisi n'est jamais touché.
L'affiche et le fond TMDB sont posés dans les captures des publications qui n'ont aucune image ;
la migration 0152 remet à zéro les marques d'examen posées avant ce correctif.

### Tracker

```cron
*/5 * * * * cd /var/www/veldra/tracker && php bin/maintenance.php >> storage/maintenance.log 2>&1
```

Purge les pairs périmés (et donc leurs IP — c'est ce qui rend la politique Zéro
Log tenable), recalcule les essaims que plus personne n'annonce, purge les
mesures et les limites de débit. Aucun torrent n'est supprimé.

---

## 9. Sondes de santé

| Cible | Attendu |
|---|---|
| `GET /connexion` (site) | 200 |
| `GET /healthz` (tracker) | 200 `{"status":"ok"}` |
| `GET /` (tracker) | page d'état lisible dans un navigateur |
| `GET /api/internal/stats` sans clé | 401 |

Utiliser `/healthz` pour la sonde du conteneur : il ne touche pas la base et
n'écrit aucune mesure.

---

## 10. Contrôles avant mise en service

```bash
php bin/backup --verifier      # les archives se relisent
php tests/run.php              # 921 tests
php tracker/tests/run.php      # 129 tests
```

Les suites de tests du site travaillent **sur la base configurée** : ne jamais
les lancer contre la production. Celles du tracker créent leur propre base
`*_test` et refusent toute base dont le nom ne finit pas par `_test`.

À vérifier une fois en ligne :

- `APP_DEBUG=false` et `SESSION_SECURE=true` ;
- `https://…/.env` renvoie 404, pas le fichier ;
- un avatar déposé s'affiche bien (piège du § 4) ;
- une pièce jointe du forum est refusée sans session ;
- `storage/backups` est injoignable depuis le web ;
- les deux crons tournent — vérifier `storage/logs/cron.log` après cinq minutes.

---

## 11. Sauvegardes

`bin/backup` produit trois archives horodatées dans `storage/backups` : les deux
bases (`mysqldump --single-transaction`) et les fichiers déposés. Chacune est
**relue après écriture** — une archive tronquée par un disque plein fait échouer
le script au lieu de dormir en silence.

Restauration :

```bash
gunzip -c storage/backups/atlas_web_AAAA-MM-JJ_HHMMSS.sql.gz | mysql atlas_web
tar -xzf storage/backups/uploads_AAAA-MM-JJ_HHMMSS.tar.gz -C storage/
```

Le répertoire est protégé par un `.htaccess` et des permissions `0640`, mais la
vraie garantie est qu'il reste hors racine web. Prévoir une copie **hors du
conteneur** : une sauvegarde qui disparaît avec le volume qu'elle sauvegarde
n'en est pas une.

---

## 12. Ce qu'il ne faut pas faire

- Mettre les deux services dans un conteneur avec un point d'entrée commun :
  le tracker doit continuer à servir quand le site est en maintenance.
- Faire lire `atlas_web` au tracker, ou l'inverse. Le seul lien autorisé est
  l'API interne authentifiée.
- Aliaser `/uploads/forum`, `/uploads/messages` ou `/uploads/torrents` en
  statique : ce sont des fichiers à accès contrôlé.
- Exposer `/api/internal/*` publiquement.
- Lancer les tests du site contre la base de production.
- Utiliser le compte de migration comme compte applicatif.

---

## 13. Mise à jour automatique depuis Git

Le serveur **tire** le code lui-même : aucun runner GitHub, aucun port ouvert
vers l'extérieur, aucun secret stocké chez GitHub. Une pull request externe ne
peut donc rien exécuter sur le serveur ; seul ce qui est fusionné dans `main`
est déployé.

Une fois, sur le serveur :

```bash
# Compte propriétaire du code, sans sudo, membre du groupe du serveur web.
adduser --system --group --home /var/www/veldra --shell /usr/sbin/nologin deploy
usermod -aG www-data deploy

git clone https://github.com/Veldra-opensource/veldra.git /var/www/veldra
chown -R deploy:www-data /var/www/veldra
chown -R www-data:www-data /var/www/veldra/storage

cp /var/www/veldra/deploy/veldra-auto-update.{service,timer} /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now veldra-auto-update.timer
```

Ensuite, toutes les deux minutes, `bin/auto-update` récupère `main`, avance
en *fast-forward* uniquement, régénère l'autoloader si `composer.json` a changé,
applique les migrations et vide le cache applicatif. Suivi :

```bash
systemctl list-timers veldra-auto-update.timer
journalctl -u veldra-auto-update.service -n 50
```

Le `.env` et `storage/` ne sont jamais suivis par Git : une mise à jour ne les
touche pas.


## Connexions derrière un proxy inverse

Sur le **site web**, Veldra limite les échecs par pseudo et par adresse d’origine. Si le dernier proxy de la chaîne n’est pas déclaré, ses visiteurs partagent le compteur réseau du proxy.

Dans le `.env` du site, inscrire dans `TRUSTED_PROXIES` uniquement les adresses des proxys maîtrisés qui relaient les requêtes. Utiliser une adresse exacte (`/32` en IPv4 ou `/128` en IPv6) pour le proxy local. Si Cloudflare fait partie de la chaîne, activer `TRUST_CLOUDFLARE` après avoir confirmé que l’entrée publique du proxy local est réservée à Cloudflare et que les en-têtes d’origine sont transmis par la chaîne de confiance. Conserver les seuils de connexion existants.

Avant ce changement, sauvegarder le `.env` hors du dépôt. Vérifier ensuite le parcours de connexion avec un compte de test depuis deux réseaux distincts. Les requêtes de deux visiteurs doivent être comptées séparément. En cas de régression, restaurer le `.env` sauvegardé.
