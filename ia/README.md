# Assistant de boutique local

Service indépendant de WordPress, en français et en malgache, pour répondre aux clients sur Messenger ou depuis un site. Chaque boutique a sa clé API, sa FAQ, son catalogue et ses conversations. Le modèle tourne avec Ollama et les données sont stockées dans SQLite. Aucune clé OpenAI n’est nécessaire.

## Lancer avec Docker

Exécuter ces commandes depuis le dossier `ia/`.

```sh
cp shops.example.json shops.local.json
python3 -c 'import secrets; print(secrets.token_urlsafe(32))'
```

Remplacer la clé d’exemple dans `shops.local.json` par la valeur générée. Créer une entrée avec sa propre clé pour chaque boutique. Le fichier contient des secrets et reste local.

```sh
docker compose up -d
docker compose exec ollama ollama pull qwen3:4b
docker compose exec ollama ollama pull bge-m3
```

Le premier démarrage télécharge les images et le modèle. Ensuite, avec les volumes conservés, l’API locale, la FAQ et le catalogue fonctionnent hors ligne. Docker peut redémarrer avec `docker compose up -d --pull never`. Le modèle de départ est configurable via `OLLAMA_MODEL` et doit être téléchargé localement. Évaluer le malgache avec de vraies conversations avant de répondre automatiquement aux clients.

Avec Python 3.9+ et Ollama déjà installé sur l’ordinateur, on peut aussi démarrer Ollama avec `OLLAMA_NO_CLOUD=1 ollama serve` puis lancer `python3 service.py` dans ce dossier, sans installer de dépendance Python.

[API Ollama](https://docs.ollama.com/api/chat) · [Modèle Qwen3](https://ollama.com/library/qwen3)

## Recherche des produits et de la FAQ

BGE-M3 indexe localement le nom, la référence et la description des produits, ainsi que les questions et réponses de la FAQ. La recherche combine la proximité de sens avec les mots-clés et donne la priorité aux références produit saisies telles quelles. Le modèle de conversation reçoit les résultats de la recherche de la boutique.

L’index se prépare à la première recherche. Pour un catalogue de plus de 24 fiches produit et entrées FAQ réunies, la préparation se fait en arrière-plan et la recherche utilise les mots-clés pendant ce temps. Les index récents sont conservés en mémoire. Si Ollama ne peut pas fournir les vecteurs, la recherche par mots-clés prend le relais. Définir `OLLAMA_EMBEDDING_MODEL=` dans `.env` pour utiliser uniquement les mots-clés.

[BGE-M3 sur Ollama](https://ollama.com/library/bge-m3)

## Ouvrir l’administration web

Dans Docker, appliquer la configuration avec `docker compose up -d` depuis `ia/`, puis ouvrir **http://127.0.0.1:8090/admin/**. Connecter une boutique avec son identifiant et la clé API correspondante dans `shops.local.json`. La clé reste en mémoire dans l’onglet.

L’interface permet d’enregistrer les consignes d’un agent, de choisir un modèle déjà installé dans Ollama, d’ajouter un produit ou d’importer un catalogue et sa FAQ au format JSON. Les données enregistrées servent à la prochaine réponse. Cette mise à jour du catalogue ne modifie pas les poids du modèle.

Le panneau de test permet de discuter en français ou en malgache et de relancer une conversation. Ces échanges restent dans le canal de test local et ne sont pas envoyés à Messenger. Pour ajouter une boutique à la liste, la déclarer d’abord dans `shops.local.json` et redémarrer le service, puis cliquer sur « Connecter une autre boutique ».

## Charger un catalogue et poser une question

```sh
export SHOP_KEY='la-clé-de-la-boutique-demo'
curl --fail-with-body -X PUT http://localhost:8090/v1/shops/demo/knowledge \
  -H "Authorization: Bearer $SHOP_KEY" -H 'Content-Type: application/json' \
  --data-binary @catalogue.example.json

curl --fail-with-body http://localhost:8090/v1/shops/demo/chat \
  -H "Authorization: Bearer $SHOP_KEY" -H 'Content-Type: application/json' \
  -d '{"conversation_id":"essai-1","message":"Manao ahoana! Ohatrinona ny kitapo vita amin’ny rofia?"}'
```

`PUT /knowledge` remplace le catalogue et la FAQ de cette boutique. Les clés `price` et `stock` acceptent `null` pour une donnée inconnue. La devise est `MGA` par défaut. Pour un site web, appeler `POST /chat` depuis son serveur et y conserver la clé. La réponse contient `reply`, `language` (`fr` ou `mg`) et `needs_human`. Une conversation confiée à l’équipe renvoie ensuite `reply: null` tant qu’elle est en pause.

`GET /handoffs` liste les conversations en pause de la boutique. `POST /resume` avec `{"conversation_id":"…","channel":"api"}` réactive l’assistant. Utiliser `"messenger"` pour une conversation Messenger. L’équipe traite les conversations Messenger directement dans sa boîte de réception. L’API ne reçoit pas les réponses manuelles de l’équipe.

## Créer un agent par boutique

Chaque boutique peut enregistrer un agent avec un nom et des consignes, par exemple le ton à employer ou quand orienter le client vers l’équipe. L’agent utilise le catalogue et la FAQ de sa boutique et répond aussi bien via l’API que via Messenger.

```sh
curl --fail-with-body -X PUT http://localhost:8090/v1/shops/demo/agent \
  -H "Authorization: Bearer $SHOP_KEY" -H 'Content-Type: application/json' \
  --data '{"name":"Soa","instructions":"Vouvoie les clients et réponds en deux phrases maximum."}'
```

`PUT /agent` crée ou remplace l’agent de cette boutique. Le nom est obligatoire (80 caractères maximum) et les consignes sont facultatives (1 200 caractères maximum). `GET /agent` retourne le profil enregistré ou `{"agent":null}` si la boutique utilise l’assistant par défaut. Tester ensuite avec `POST /chat` et un nouvel identifiant de conversation. Après mise à jour du code sur une installation existante, redémarrer le service pour créer la table des agents.

## API de stock en direct, facultative

Ajouter une section de ce type à la boutique dans `shops.local.json`.

```json
"stock_api": {
  "url": "https://stock.example.com/produit",
  "token": "jeton-en-lecture-seule"
}
```

Le modèle peut demander une consultation du prix ou du stock. Le service fait un GET vers cette seule URL configurée, avec `?sku=SAC-001` et un en-tête Bearer si un jeton est renseigné. L’API de la boutique doit retourner par exemple `{"sku":"SAC-001","stock":4,"price":35000,"currency":"MGA"}`. Seules les références trouvées dans le catalogue de la boutique sont admises. Les champs privés de la réponse sont écartés. Pour une boutique hors ligne, omettre ce réglage ou utiliser une source de stock joignable sur le réseau local. Pour WordPress, un connecteur peut publier le catalogue avec l’API ci-dessus ou exposer le format de stock attendu.

## Connecter Messenger

Le but est d’obtenir un jeton de Page permanent et de le coller dans l’administration. Les étapes 1 à 4 se font une seule fois pour la plateforme. Les étapes 5 à 7 se refont pour chaque Page. Il faut un compte Facebook avec le contrôle total de la Page.

Trois jetons interviennent :

| Jeton | Créé par | Rôle | Où il va |
| --- | --- | --- | --- |
| Jeton de vérification | Vous, au hasard | Valider le webhook auprès de Meta | Réglages de la plateforme et Meta |
| Jeton utilisateur (type User) | Meta, pour votre compte | Obtenir le jeton de Page | Nulle part, il sert d’intermédiaire |
| Jeton de Page (type Page) | Meta, pour la Page | Répondre au nom de la Page | Rubrique **Messenger** de la boutique |

### Une seule fois pour la plateforme

1. **Clé admin.** Ajouter `IA_ADMIN_KEY` dans `ia/.env`, générée avec `python3 -c 'import secrets; print(secrets.token_urlsafe(32))'`. Elle doit faire au moins 32 caractères et différer de toutes les clés de boutique, sinon le service refuse de démarrer. Appliquer avec `docker compose up -d --force-recreate assistant` : un simple redémarrage ne relit pas `.env`.
2. **App Meta.** Dans [Meta for Developers](https://developers.facebook.com), créer une app. Dans **Cas d’utilisation**, ajouter **Interagir avec les clients sur Messenger from Meta**. Dans **Personnaliser** → **Autorisations**, ajouter `pages_messaging`, `pages_manage_metadata`, `pages_read_engagement` et `pages_show_list` jusqu’au statut « Prête pour le test ». Noter l’identifiant de l’app et sa clé secrète dans **Paramètres de l’app** → **Général**.
3. **Réglages de la plateforme.** Dans l’administration, ouvrir **Réglages de la plateforme** avec `IA_ADMIN_KEY`. Enregistrer l’identifiant de l’app, son secret, la version Graph (par exemple `v27.0`, celle de l’explorateur Graph) et un jeton de vérification aléatoire (`python3 -c 'import secrets; print(secrets.token_urlsafe(24))'`). Le relais SMTP se configure au même endroit.
4. **Webhook.** Publier `/webhooks/messenger` via un proxy HTTPS (par exemple `https://ia.infiny.mg/webhooks/messenger`). Dans **Paramètres de l’API Messenger** → **Configurer les webhooks**, saisir cette URL et le même jeton de vérification, puis **Vérifier et enregistrer**. Un ancien proxy BotNix peut aussi diriger `/webhook/` vers ce service.

### Pour chaque Page

5. **Abonner la Page.** Dans **Paramètres de l’API Messenger** → **Générer des jetons d’accès**, cliquer sur **Connecter**, choisir la Page et accepter toutes les autorisations. Sur la ligne de la Page, **Ajouter des abonnements** → cocher uniquement `messages`.
6. **Jeton de Page permanent.**
   1. Dans l’[explorateur Graph](https://developers.facebook.com/tools/explorer/), choisir l’app (pas l’app par défaut) et **Token utilisateur**. Ajouter les quatre autorisations, puis **Generate Access Token**. Dans la fenêtre Facebook, cliquer sur **Modifier l’accès précédent** et cocher la Page.
   2. Coller ce jeton dans le [débogueur de jetons](https://developers.facebook.com/tools/debug/accesstoken/). Vérifier dans **Étendues granulaires** que les autorisations portent sur la Page, et noter son identifiant. Le débogueur affiche Type User et une expiration dans une heure : c’est normal.
   3. En bas du débogueur, cliquer sur **Étendre le token d’accès** et copier le **nouveau** jeton affiché sous le bouton.
   4. Dans l’explorateur, avec ce jeton prolongé, lancer `ID_PAGE?fields=id,name,access_token`. La valeur `access_token` est le jeton de Page. `me/accounts` peut revenir vide quand la Page dépend d’un portefeuille Business : la requête directe contourne ce cas.
   5. Contrôler ce jeton dans le débogueur : Type Page, la bonne Page, Expiration Jamais, et `pages_manage_metadata` dans les portées.
7. **Lier et tester.** Dans la rubrique **Messenger** de la boutique, saisir l’identifiant et le jeton de la Page, puis **Vérifier et lier la Page**. Le service vérifie l’identité de la Page et son abonnement auprès de Meta. Tester depuis Messenger avec un compte qui a un rôle sur l’app : tant que l’app n’est pas publiée, Meta ne transmet que leurs messages. Répondre à tous les clients demande le contrôle de l’app par Meta, puis sa publication.

Le jeton de Page permet d’écrire au nom de la Page : le conserver uniquement dans l’administration.

### Erreurs courantes

| Symptôme | Cause | Solution |
| --- | --- | --- |
| Formulaire absent de la rubrique Messenger | Réglages de la plateforme incomplets | Étape 3 |
| « Accès plateforme refusé » | Conteneur lancé avant l’ajout de la clé, ou clé identique à une clé de boutique | Clé distincte, puis recréer le conteneur (étape 1) |
| « Meta n’a pas pu vérifier la Page » | Meta refuse le jeton, sans détail affiché | Inspecter le jeton dans le débogueur |
| « Cannot parse access token » | Jeton tronqué ou mauvais texte collé | Recopier avec le bouton Copier ; le jeton commence par `EAA` |
| « requires the pages_read_engagement permission » | Jeton créé avant l’ajout de l’autorisation | Ajouter l’autorisation, refaire l’étape 6 |
| Page absente du menu « Utilisateur ou Page » | Page non cochée lors de l’autorisation | **Modifier l’accès précédent**, cocher la Page |
| `me/accounts` renvoie `data` vide | Page gérée par un portefeuille Business | Requête directe `ID_PAGE?fields=id,name,access_token` |
| Débogueur : Type User ou expiration dans une heure | Jeton utilisateur non prolongé | Étape 6, points 3 et 4 |
| « Abonnez cette Page au champ messages » | Abonnement manquant | Étape 5 |
| L’agent répond aux testeurs mais pas aux clients | App non publiée | Contrôle de l’app par Meta, puis publication |

Les anciennes valeurs de configuration servent au démarrage. Après une sauvegarde depuis l’administration, les valeurs enregistrées dans SQLite sont utilisées. Les secrets et jetons sont conservés côté serveur sans être renvoyés à l’interface. Délier une Page arrête les réponses locales. L’abonnement Meta se gère dans le tableau de bord de l’application.

Le webhook vérifie la signature et met les messages reçus en file avant d’accuser réception. Le service traite les messages texte entrants, ignore les échos, déduplique les événements par Page et répond via l’API Meta. Les pièces jointes et les campagnes sortantes sont hors du périmètre. En cas de coupure réseau, Messenger ne peut ni livrer un nouveau message au serveur ni transmettre sa réponse. Les tâches déjà reçues sont conservées. Après quatre échecs, la conversation apparaît dans `/handoffs`. Si Meta reçoit une réponse mais que son accusé de réception se perd, une nouvelle tentative peut transmettre la même réponse.

[Configuration des webhooks Meta](https://developers.facebook.com/docs/graph-api/webhooks/getting-started/) · [API d’envoi Messenger](https://developers.facebook.com/documentation/business-messaging/messenger-platform/send-messages)

### Prévenir les responsables de la Page

Quand l’agent demande une intervention, il annonce le transfert en français ou en malgache et met la conversation en pause. Les responsables reprennent l’échange dans la boîte de réception de la Page. Une alerte par e-mail est mise en file à chaque nouveau transfert Messenger si la boutique a des destinataires configurés. Le panneau de test ne déclenche aucune alerte.

Dans **Messenger → Destinataires des alertes**, renseigner les e-mails et les identifiants Messenger des responsables. Le PSID est le champ numérique `sender.id` d’un message reçu par le webhook de cette Page. Configurer uniquement les responsables qui ont accepté les alertes. Chaque responsable doit ensuite avoir écrit à la Page dans les dernières 24 heures pour recevoir les alertes Messenger. L’e-mail suit sa propre file. Dans **Conversations à reprendre**, l’équipe peut réactiver l’agent après avoir répondu depuis la boîte de réception de Meta.

### Réponses rapides inspirées de BotNix

Dans **Catalogue et FAQ → Ajouter une réponse rapide Messenger**, saisir la question, les déclencheurs, la langue et la réponse à envoyer, puis enregistrer les données. Un déclencheur doit correspondre au message entier, en ignorant la casse, les accents et la ponctuation. Par exemple, « Livraison ? » correspond au déclencheur `livraison`. Le champ JSON est `messenger_triggers` sur une entrée FAQ. Les messages sans correspondance passent à l’agent de la boutique. Essayer ces deux cas dans **Tester l’agent**.

### Transfert au responsable

La négociation du prix et le suivi d’une livraison en cours déclenchent un transfert pour toutes les boutiques. Dans **Transfert au responsable**, ajouter les expressions propres à la boutique, une par ligne. La recherche d’expressions ignore les accents, la ponctuation et la casse. Les expressions configurées déclenchent le transfert avant la FAQ et le modèle. En production, la conversation Messenger est mise en pause et les alertes configurées sont envoyées. Le chat de test simule ce transfert.

### Corriger et mémoriser

Dans **Conversations à reprendre** ou sous une réponse de **Tester l’agent**, cliquer sur **Corriger et mémoriser**. Saisir une question et une réponse réutilisables, sans données personnelles. L’enregistrement ajoute la réponse à la FAQ de la boutique ou corrige une question équivalente. La correction sert aux prochaines réponses et laisse la conversation Messenger en pause jusqu’à sa réactivation.

Dans **Entraîner mon IA**, ajouter une ou plusieurs questions avec leurs réponses et les enregistrer ensemble. Chaque question rejoint la FAQ de la boutique ou met à jour sa réponse existante si elle diffère uniquement par la casse, les accents ou la ponctuation. Enregistrer jusqu’à 50 questions à la fois, dans la limite de 300 entrées dans la FAQ.

Pour un fichier complet, utiliser **Importer un fichier d’entraînement** dans la même rubrique. Le fichier peut être en JSON ou en JSONL : une liste de questions-réponses (`question`, `answer`, éventuellement sous `faq` ou `entries`), ou des conversations au format `messages` (system, user, assistant), comme `infiny_train.json`. Seuls les échanges d’une question et d’une réponse sont retenus. Les conversations à plusieurs échanges, les scénarios simulés (message système contenant « simul »), les questions de plus de 200 caractères et les réponses de plus de 500 caractères sont ignorés, avec un résumé avant l’import. L’envoi se fait par lots de 50, dans la limite de 300 questions par boutique. Le même lecteur sert aux **connaissances communes**. Ne pas importer les fichiers de validation : ils servent à tester l’agent.

Le fichier [formation-fr.json](formation-fr.json) contient un jeu de questions clients générales en français. Il peut être chargé dans une autre boutique avec `POST /v1/shops/{boutique}/training` et sa clé API. Vérifier les entrées déjà présentes avant de réimporter le fichier, car une question équivalente met à jour sa réponse. Renseigner les coordonnées et les conditions réelles de la boutique dans sa FAQ.

### Connaissances communes

Les connaissances communes sont une FAQ partagée par toutes les boutiques, jusqu’à 500 questions. Elles se gèrent dans **Réglages de la plateforme**, avec `IA_ADMIN_KEY`. À chaque réponse, l’agent consulte la FAQ de la boutique puis les questions communes. Si une boutique a sa propre réponse à une question équivalente (casse, accents et ponctuation ignorés), c’est la sienne qui est utilisée. Les questions communes ne comptent pas dans la limite de 300 de chaque boutique.

Dans l’interface, charger un fichier JSON (`{"faq": [...]}`, `{"entries": [...]}` ou une liste de `{"question", "answer"}`), puis choisir :

- **Ajouter et mettre à jour** : ajoute les nouvelles questions et remplace la réponse des questions déjà présentes ;
- **Remplacer tout** : remplace toutes les questions communes par le contenu affiché.

Avec l’API, depuis le serveur :

```sh
# Ajouter ou mettre à jour (500 questions maximum par envoi)
curl --fail-with-body -X POST http://127.0.0.1:8090/v1/admin/training \
  -H "Authorization: Bearer $IA_ADMIN_KEY" -H 'Content-Type: application/json' \
  --data-binary @formation-fr.json

# Lire, ou tout remplacer avec {"faq": [...]}
curl --fail-with-body http://127.0.0.1:8090/v1/admin/knowledge -H "Authorization: Bearer $IA_ADMIN_KEY"
```

La rubrique **Catalogue** de chaque boutique affiche le nombre de questions communes disponibles.

## Exploitation

Lancer une instance du service par base SQLite. Le port est local par défaut. Pour le pilote, limiter les requêtes au niveau du proxy HTTPS et n’exposer les routes privées qu’aux intégrations autorisées. Sauvegarder la base SQLite et protéger `shops.local.json`. Le pilote conserve l’historique dans SQLite, sans purge automatique. Définir la rétention et organiser l’accès des opérateurs avant une mise en location. La gestion des abonnements et la facturation se font en dehors de ce service.

Les vérifications de service s’exécutent avec `python3 -B -m unittest -v` depuis `ia/`, avec Ollama et Meta simulés.
