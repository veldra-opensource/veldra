<div align="center">

# Veldra

**Une plateforme communautaire de partage BitTorrent privée, pensée pour durer.**
Rapide, sobre, respectueuse de la vie privée. Sans framework, sans pisteur, sans email.

[![CI](https://github.com/Veldra-opensource/veldra/actions/workflows/ci.yml/badge.svg)](https://github.com/Veldra-opensource/veldra/actions/workflows/ci.yml)

[veldra.cc](https://veldra.cc)

<img src="docs/captures/tableau-de-bord.png" alt="Tableau de bord de Veldra" width="900">

</div>

---

## Sommaire

- [Pourquoi Veldra](#pourquoi-veldra)
- [Aperçu](#aperçu)
- [Fonctionnalités](#fonctionnalités)
- [Architecture](#architecture)
- [Installation](#installation)
- [Tests](#tests)
- [Documentation](#documentation)
- [Contribuer](#contribuer)
- [Sécurité](#sécurité)
- [Licence](#licence)

---

## Pourquoi Veldra

Veldra est plus qu'un catalogue de torrents : c'est un lieu de partage, d'entraide et de discussion, avec une progression qui récompense ceux qui font vivre la communauté.

- **Vie privée d'abord** : politique *Zero Log*. Aucune IP, aucun historique de navigation ou de recherche n'est enregistré. Pas d'email à l'inscription, pas de publicité, pas de pisteur tiers.
- **Sécurité par défaut** : requêtes préparées partout, CSRF sur chaque formulaire, mots de passe et codes secrets en Argon2id, en-têtes HTTP durcis, comptes SQL séparés pour l'application et les migrations.
- **Sanctions réversibles** : aucun bannissement automatique définitif. Des restrictions progressives, et toujours une voie de réhabilitation.
- **Code maintenable** : PHP moderne typé strictement, couches séparées (contrôleurs, services, repositories, vues), Core maison léger, aucune dépendance lourde.

---

## Aperçu

<table>
  <tr>
    <td width="50%"><img src="docs/captures/connexion.png" alt="Connexion par pseudo et mot de passe"></td>
    <td width="50%"><img src="docs/captures/forum.png" alt="Forum communautaire"></td>
  </tr>
  <tr>
    <td align="center"><sub>Connexion sans email : pseudo et mot de passe</sub></td>
    <td align="center"><sub>Forum : présentations, entraide, annonces</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="docs/captures/boutique.png" alt="Boutique de points bonus"></td>
    <td width="50%"><img src="docs/captures/classements.png" alt="Classements des membres"></td>
  </tr>
  <tr>
    <td align="center"><sub>Boutique : les points gagnés en partageant s'échangent ici</sub></td>
    <td align="center"><sub>Classements : seed, upload, réputation, ancienneté</sub></td>
  </tr>
</table>

---

## Fonctionnalités

| | |
|---|---|
| **Comptes** | Inscription sans email (pseudo, mot de passe), codes de récupération à usage unique, limitation des tentatives sans stockage d'IP |
| **Catalogue** | Catégories et attributs (qualité, source, codec, langue…), recherche plein texte, favoris, commentaires, NFO, fiches enrichies |
| **Upload** | Validation du fichier `.torrent`, contrôle du seed, file de validation par l'équipe, releases d'équipes |
| **Ratio** | Ratio, temps de seed, Hit & Run avec rattrapage possible, freeleech global, par torrent ou acheté |
| **Progression** | Expérience et niveaux, badges, réputation sur le forum, points bonus, mini-jeux, boutique |
| **Communauté** | Forum complet, messagerie privée, chat, demandes et offres, concours et objectifs communautaires, classements |
| **Notifications** | Centre de notifications et Web Push (VAPID), sans service tiers de suivi |
| **Administration** | Rôles et permissions dynamiques, modération, journal staff, actualités, réglages du site sans toucher au code |
| **API** | API v1 à jetons personnels, flux RSS, indexeur **Torznab** compatible Radarr, Sonarr et Prowlarr |
| **Interface** | Thème sombre soigné, design tokens CSS, icônes SVG maison, responsive, aucun JavaScript ni CSS inline |

Le détail complet se trouve dans [FEATURES.md](FEATURES.md).

---

## Architecture

```
┌──────────────────────┐   API interne authentifiée   ┌──────────────────────┐
│     Veldra Web       │ ───────────────────────────▶ │    Veldra Tracker    │
│  (ce dépôt)          │                              │  (service séparé)    │
│  comptes, catalogue, │                              │  announce, scrape,   │
│  forum, ratio…       │                              │  peers, passkeys     │
│  base : atlas_web    │                              │  base dédiée         │
└──────────────────────┘                              └──────────────────────┘
```

Le site et le moteur BitTorrent sont **deux services indépendants** : ni base ni processus partagés. Le tracker reste disponible même quand le site est arrêté. Ce dépôt contient **le site**. Le moteur du tracker n'est pas publié ; le site lui parle par une API interne protégée par une clé secrète (`TRACKER_API_KEY`), décrite côté client dans `app/Services/TrackerClient.php`.

```
app/          Core maison, contrôleurs, services, repositories, modèles
bootstrap/    Démarrage de l'application
config/       Configuration (lit le fichier .env)
database/     Migrations et seeders
public/       Point d'entrée web et ressources (CSS, JS, images)
routes/       Déclaration des routes
views/        Gabarits PHP (affichage uniquement)
tests/        Tests unitaires et fonctionnels
bin/          Commandes (cron, sauvegarde, synchronisation…)
```

Les règles de conception sont décrites dans [ARCHITECTURE.md](ARCHITECTURE.md).

---

## Installation

### Prérequis

- PHP **8.3 ou plus** avec `pdo_mysql`, `mbstring`, `sodium`, `curl`, `openssl`, `gd`
- MariaDB 10.6+ ou MySQL 8+
- Composer (uniquement pour générer l'autoloader)

### Démarrage local

```bash
git clone https://github.com/Veldra-opensource/veldra.git
cd veldra
composer dump-autoload
cp .env.example .env
```

Renseignez `.env` : au minimum `APP_KEY` (`openssl rand -hex 32`), `DB_PASSWORD`, `DB_MIGRATION_PASSWORD`, et `APP_ENV=local` pour obtenir le jeu de démonstration. Puis :

```bash
bin/dev-db start                     # MariaDB en espace utilisateur, port 3307 (facultatif)
php database/migrate.php             # crée le schéma
php database/migrate.php --seed      # catégories, rôles, données de démonstration
php -S 127.0.0.1:8000 -t public public/router.php
```

Le site répond sur `http://127.0.0.1:8000`. Hors production, les seeders créent un compte de démonstration : `Demo` / `veldra2025`. Ces comptes ne sont **jamais** créés quand `APP_ENV=production`.

### En production

Le guide [DEPLOY.md](DEPLOY.md) couvre Nginx, PHP-FPM, les droits des dossiers, les comptes SQL séparés (`atlas_app` sans droits DDL, `atlas_migrator` réservé aux migrations), les tâches cron et les sauvegardes.

---

## Tests

```bash
php tests/run.php
```

Les tests unitaires tournent sans base de données ; les tests fonctionnels sont ignorés automatiquement si MariaDB n'est pas joignable. La CI GitHub les lance à chaque push et à chaque pull request.

---

## Documentation

| Document | Contenu |
|---|---|
| [ARCHITECTURE.md](ARCHITECTURE.md) | Structure, couches, injection de dépendances, configuration |
| [FEATURES.md](FEATURES.md) | Périmètre fonctionnel complet et décisions de conception |
| [DATABASE.md](DATABASE.md) | Rôles et permissions dynamiques |
| [SECURITY.md](SECURITY.md) | Sécurité, politique Zero Log, durcissement |
| [ANTI_ABUSE.md](ANTI_ABUSE.md) | Trust score, détection de triche, restrictions progressives |
| [UI.md](UI.md) | Identité visuelle, composants, design tokens |
| [DEPLOY.md](DEPLOY.md) | Mise en production |

---

## Contribuer

Les contributions sont les bienvenues. Avant d'ouvrir une pull request :

1. Lisez [ARCHITECTURE.md](ARCHITECTURE.md) et les règles de [CLAUDE.md](CLAUDE.md) (valables pour tout le monde, humains compris).
2. Respectez la séparation des couches : pas de SQL dans un contrôleur ou une vue, pas de CSS ni de JavaScript inline, pas de couleur codée en dur.
3. Typez tout (`declare(strict_types=1);`), suivez PSR-12, ajoutez un test.
4. Lancez `php tests/run.php` : la CI doit être verte.

Bugs et idées : [ouvrir une issue](https://github.com/Veldra-opensource/veldra/issues/new/choose).

---

## Sécurité

Une faille ? Merci de **ne pas** ouvrir d'issue publique. Utilisez le [signalement privé de vulnérabilité](https://github.com/Veldra-opensource/veldra/security/advisories/new) de GitHub.

---

## Licence

Distribué sous licence **GNU GPL v3**. Voir [LICENSE](LICENSE).

<div align="center"><sub>Fait avec soin pour une communauté qui partage.</sub></div>
