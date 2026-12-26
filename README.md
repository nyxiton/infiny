# Infiny — WordPress avec MariaDB

Environnement Docker local : WordPress (Apache / PHP 8.3) et MariaDB 11.4.
WordPress utilise directement MariaDB, sans adaptateur PostgreSQL.

## Démarrer

Installer et démarrer Docker Desktop ou Docker Engine avec Docker Compose v2.
Un fichier `.env` local contient les mots de passe générés et est exclu de Git.
Pour un nouveau clone, copier `.env.example` vers `.env` et remplacer les deux mots de passe.

```sh
docker compose config --quiet
docker compose up -d --build --remove-orphans
```

Ouvrir http://localhost:8080 et suivre l'assistant WordPress pour créer le site
et le compte administrateur. Le port est configurable avec `WORDPRESS_PORT` dans `.env`.
Le site est accessible uniquement depuis la machine locale. MariaDB n'expose aucun port
sur la machine et reste accessible aux conteneurs sur `mariadb:3306`.

## Remplacement de PostgreSQL

Cette configuration utilise de nouveaux volumes :

- `infiny_wordpress_mariadb_data` : fichiers de la nouvelle installation WordPress ;
- `infiny_mariadb_data` : nouvelle base MariaDB.

L'ancienne installation n'est pas migrée automatiquement. Les volumes
`infiny_wordpress_data` et `infiny_postgres_data` sont conservés par la commande
de démarrage ci-dessus, ainsi que les anciens identifiants PostgreSQL dans `.env`.
Le conteneur PostgreSQL devenu orphelin est retiré, sans supprimer son volume.
Le nouveau WordPress ne charge ni PG4WP ni l'ancien `wp-config.php`.
Pour récupérer des données, prévoir un export/import adapté avant de supprimer les anciens volumes.

## Commandes utiles

```sh
docker compose ps
docker compose logs -f wordpress mariadb
docker compose down
docker compose up -d
```

Les volumes conservent la base, les médias, les thèmes, les extensions et la configuration
après un arrêt ou une recréation des conteneurs. Changer les identifiants MariaDB dans `.env`
ne modifie pas les comptes d'une base déjà initialisée.

## Sauvegarde

```sh
mkdir -p backups
docker compose exec -T mariadb sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb-dump --single-transaction -u "$MARIADB_USER" "$MARIADB_DATABASE"' > backups/wordpress-mariadb.sql
```

Sauvegarder aussi le volume `infiny_wordpress_mariadb_data` pour conserver les médias,
les thèmes et les extensions. Le dossier `backups/` est exclu de Git.

## Vérifier le démarrage

```sh
docker compose ps
docker compose logs --tail=100 wordpress mariadb
curl -I http://localhost:8080/wp-admin/install.php
```

Après l'installation, vérifier l'accès à l'administration et à la page des mises à jour.
Cette configuration est destinée au développement local.

## Gestion multi boutique physique

Module indépendant pour gérer les boutiques qui louent un espace dans le local commercial.
Il tourne sur un WordPress + WooCommerce dédié (`wordpress-physique`), avec sa propre base
MariaDB (`mariadb-physique`) : aucune donnée n'est partagée avec le WordPress principal ni
avec le boutique-admin existant (un WordPress par boutique). Le code est dans `boutique-physique/`.

### Installation

```sh
docker compose up -d --build mariadb-physique wordpress-physique
docker compose run --rm wordpress-physique-cli wp core install --url=https://location.infiny.mg \
  --title="Local Infiny" --admin_user=<identifiant> --admin_email=<email> --prompt=admin_password
docker compose run --rm wordpress-physique-cli php -d memory_limit=1G /usr/local/bin/wp core update
docker compose run --rm wordpress-physique-cli php -d memory_limit=1G /usr/local/bin/wp plugin install woocommerce --activate
docker compose run --rm wordpress-physique-cli php -d memory_limit=1G /usr/local/bin/wp option update woocommerce_currency MGA
```

Le site écoute sur `127.0.0.1:8082` (`WORDPRESS_PHYSIQUE_PORT`). Côté serveur, ajouter à Caddy :

```
location.infiny.mg {
    reverse_proxy 127.0.0.1:8082
}
```

La page d'accueil du site ouvre directement la gestion (`/?physique=1`).

### Fonctionnement

- **Administrateur du local** (administrateur WordPress) : ajoute, modifie, retire ou supprime
  les boutiques, crée leurs comptes, choisit en haut de page la boutique sur laquelle il travaille
  (ou « Toutes les boutiques » pour la vue d'ensemble), enregistre les ventes, les versements,
  les paiements et les loyers.
- **Compte boutique** (rôle « Boutique physique ») : voit uniquement sa boutique — tableau de bord,
  ventes, argent, journal — en lecture seule ; il peut ajouter et modifier ses produits et son stock.
  Il n'a pas accès à l'administration WordPress. Une boutique retirée ne peut plus se connecter.
- **Ventes** : vraies commandes WooCommerce marquées par boutique. Deux types :
  *payée sur place* (le local encaisse, puis doit la somme à la boutique, commission déduite) ou
  *récupération* (le client a payé la boutique ; le stock baisse, seule la commission compte, due par
  la boutique). L'annulation remet le stock.
- **Argent**, options cochées par boutique : commission (taux figé sur chaque vente), loyer mensuel
  (mois dus, payés, impayés, possibilité de le retenir sur le solde). Les versements à la boutique
  et les paiements reçus de la boutique sont toujours suivis, avec le solde restant.
- **Journal** : chaque action (connexions, boutiques, comptes, produits avec avant → après, ventes,
  annulations avec motif, mouvements d'argent, suppressions avec motif) est enregistrée avec la date,
  l'utilisateur et l'adresse IP. Les changements faits directement dans WooCommerce sont aussi notés
  (« hors interface »). Le journal ne se modifie pas ; l'admin peut l'exporter en CSV.

### Importer les produits d'un boutique-admin

Quand une boutique du local a aussi son WordPress boutique-admin hébergé ici, ses produits
peuvent être importés dans la gestion du local au lieu d'être ressaisis.

#### 1. Créer une clé API dans le boutique-admin de la boutique

Dans l'administration WordPress du boutique-admin : WooCommerce › Réglages › Avancé ›
API REST › **Ajouter une clé**.

- Description : `Gestion du local` ;
- Utilisateur : un administrateur ;
- Permissions : **Lecture** (la gestion du local n'écrit jamais dans le boutique-admin).

Copier la clé client `ck_…` et le secret client `cs_…` : WooCommerce ne les affiche qu'une fois.

#### 2. Relier la boutique

Dans la gestion du local (compte administrateur) : Boutiques › la boutique › section
« Boutique en ligne boutique-admin » :

- cocher **Relier son boutique-admin** ;
- **Adresse du site** :
  - si le boutique-admin tourne sur le même serveur, indiquer son service Docker
    (`http://wordpress`, `http://wordpress-copy`, …) : la connexion reste interne au serveur ;
  - sinon son adresse publique en `https://…` (le `http://` n'est accepté que pour un service Docker) ;
- coller la **clé** `ck_…` et le **secret** `cs_…`, puis enregistrer.

Le secret est chiffré en base et n'est jamais réaffiché. Pour modifier la liaison sans changer
le secret, laisser son champ vide. Décocher la case retire la liaison. Chaque modification
est inscrite au journal (sans la clé ni le secret).

#### 3. Importer

Choisir la boutique en haut de page, puis Produits et stock › **Importer depuis boutique-admin**.
L'aperçu liste les produits du boutique-admin avec leur état dans le local :

- **Nouveau** : pas encore dans le local ;
- **À mettre à jour** : déjà importé, avec les champs qui ont changé (nom, prix, photo…) ;
- **À jour** : rien à faire ;
- **Variantes : ignoré** : les produits à options (tailles, couleurs) ne sont pas importés.

Choisir le mode de stock, cocher les produits, puis **Importer les produits cochés** :

- **Garder le stock du local** (par défaut) : un nouveau produit démarre à 0, la boutique saisit
  ensuite ce qu'elle dépose réellement au local ; le stock des produits existants n'est pas touché ;
- **Reprendre le stock de la boutique en ligne** : le stock du local prend la valeur du boutique-admin.

L'administrateur et le compte de la boutique peuvent lancer l'import ; seul l'administrateur
configure la liaison.

#### Bon à savoir

- Sont importés : nom, référence, prix, description courte et photo principale.
- Un produit importé reste lié à son original : un nouvel import le met à jour, sans doublon.
  Un produit déjà saisi à la main avec la même référence est relié au lieu d'être dupliqué.
- Si une référence est déjà utilisée par une autre boutique du local, ce produit n'est pas
  importé ; il est nommé dans le message affiché après l'import.
- Chaque import, et chaque produit créé ou modifié (« Source : boutique-admin »), est inscrit au journal.
- Messages d'erreur courants : « refuse la clé API » → clé, secret ou permission incorrects ;
  « ne répond pas » → adresse du site ou nom du service Docker incorrect.
- Mise à jour du serveur : `git pull` suffit, les nouvelles colonnes de la base sont ajoutées
  automatiquement au premier chargement de la page.
