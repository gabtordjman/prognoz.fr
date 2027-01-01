# Prognoz

Site de pronostics entre potes (foot, basket, tennis).  
Gratuit, sans argent réel : on joue pour les points et le classement.

|         |                                      |
| ------- | ------------------------------------ |
| Site    | [prognoz.fr](https://www.prognoz.fr) |
| Version | **1.5.0**                            |

Le serveur web ne doit servir que le dossier **`public/`**. Le reste (`app/`, `.env`, etc.) reste hors web.

---

## Contenu

**Cœur**
- Matchs (The Odds API, seulement les compétitions dont le score est publié) : 1/N/2, score exact, buteur, équipe préférée
- Résultats automatiques : football-data.org (grands championnats) et The Odds API (le reste)
- Ticket de pronos + points / séries / saisons (marchés durs = bonus, sans pénalité)
- Communautés, amis, chat chiffré
- Classements saison

**Autour (Mon espace)**
- Compte, photo, bio, sport favori
- Boutique + tenue de joueur (cosmétiques)
- Thèmes d’apparence (Bulletin, Pitch, Vestiaire, Cabine, Clásico)

**Ops**
- Événements site, annonces admin, notifications push
- Admin web : scores, sync, pronos joueurs, maintenance `.env`

---

## Installer en local (XAMPP / lab)

1. Vhost ou alias pointé sur `public/`
2. Copier `.env.example` → `.env` (BDD, `APP_URL`, clés)
3. Importer `schema.sql` (install neuve) **ou** les fichiers de `db/migrations/` dans l’ordre
4. PHP : `pdo_mysql`, `mbstring`, `openssl`, `gd`, `fileinfo`
5. Dossiers en écriture : `public/uploads/`, `var/`
6. `composer install` (push)
7. En prod : `APP_BETA=0`

Générer la clé de chiffrement :

```bash
php -r "echo base64_encode(random_bytes(32)) . PHP_EOL;"
```

Variables : voir [`.env.example`](.env.example) (`ODDS_API_KEY`, `API_FOOTBALL_KEY`, `APP_MAINTENANCE`, etc.).  
Pas à pas lab : [`docs/lab-setup.md`](docs/lab-setup.md) ou le wiki **Installation**.

---

## Passage automatique

Toutes les dix minutes, le serveur lance `php tools/passage.php` (en `www-data`). Il fait tout :
calendrier, résultats, points, pourcentages, fin de saison, ménage, rappels. Détail dans `app/results.php`.

- Une seule clé The Odds API suffit : 500 crédits par mois, répartis jour par jour.
- Sans clé football-data.org, tous les résultats passent par The Odds API et coûtent plus de crédits.
- État du dernier passage : Admin, Tableau de bord.

---

## Admin

```bash
php tools/generate_admin_credentials.php
# coller ADMIN_PANEL_SLUG, ADMIN_USERNAME, ADMIN_PASSWORD_HASH dans .env
```

Accès : `/admin/?s=SLUG` — doc dans [`public/admin/README.md`](public/admin/README.md).

---

## Déployer

1. Code sur le serveur, DocumentRoot = `public/`
2. `composer install --no-dev`
3. `.env` prod à jour
4. Migrations si besoin (`008_site_events.sql`, etc.)
5. Droits `uploads/` + `var/`
6. Cron actif
7. Test rapide : un prono → un score → une notif

```bash
rsync -avz --exclude '.env' --exclude 'vendor/' --exclude 'var/cache/' \
  --exclude 'public/uploads/avatars/*' \
  ./ user@SERVEUR:/var/www/prognoz/
```

Ou `git pull` depuis Gitea.

---

## Arborescence utile

```
app/            PHP métier
public/         Racine web
db/migrations/  SQL incrémental (source de vérité)
wiki/           Pages pour le Wiki Gitea
docs/           Notes lab / API
lang/           FR / EN
tools/          CLI (sync, vapid, diagnose…)
```

Ne pas versionner : `.env`, caches, uploads utilisateurs.
