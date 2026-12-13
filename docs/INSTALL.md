
# Installation de l'Egg Transmission

Ce document décrit l'installation de Transmission sur Pelican, à partir de l'image Docker personnalisée fournie par ce dépôt.

L'installation décrite ici couvre la construction de l'image Docker, l'import de l'Egg et la création d'un serveur Transmission.

Le webhook d'administration est facultatif. Son installation et son fonctionnement sont documentés séparément dans `WEBHOOK.md`.

Les étapes sont présentées dans l'ordre recommandé.

---

## 1. Prérequis et récupération du dépôt

Il faut disposer de :

- Un panel Pelican fonctionnel.

- Un ou plusieurs nœuds Wings opérationnels.

- Docker installé sur chaque nœud Wings concerné.

Récupérer l'intégralité du dépôt GitHub :

       git clone https://github.com/olaulau/pelican-transmission-egg.git

       cd pelican-transmission-egg

Le dépôt contient les fichiers nécessaires à la construction de l'image, à l'import de l'Egg et à la documentation.

### Préparation globale d'Apache (si le webhook et le reverse proxy sont utilisés)

Cette préparation est à effectuer une seule fois sur le serveur qui héberge Apache et le reverse proxy, et non à chaque création de serveur Transmission.

Créer le répertoire destiné aux challenges Let's Encrypt :

       install -d -m 0755 /var/www/letsencrypt/.well-known/acme-challenge

Activer les modules Apache nécessaires au reverse proxy et à HTTPS :

       a2enmod proxy proxy_http ssl rewrite

Ces commandes nécessitent les droits root. Elles supposent qu'Apache est déjà installé. L'installation et la configuration du webhook sont décrites séparément dans `WEBHOOK.md`.

## 2. Construction de l'image Docker

L'image Docker n'est pas publiée dans un registre : elle doit être construite localement sur les nœuds Wings.

Cette étape est obligatoire.

L'Egg doit référencer l'image locale suivante :

       ~local/transmission-debian13:v2

Le préfixe `~` indique à Wings que l'image est locale et qu'il ne doit pas tenter de la télécharger depuis un registre Docker.

Le nom réel de l'image Docker, utilisé lors de sa construction, reste `local/transmission-debian13:v2`, sans le préfixe `~`.

Chaque nœud Wings susceptible d'héberger un serveur Transmission doit disposer de cette image localement.

### 2.1. Copier le dépôt sur le nœud Wings

Copier le dépôt sur le nœud Wings, dans un répertoire de travail.

Par exemple :

       mkdir -p /opt/pelican-transmission-egg

       cd /opt/pelican-transmission-egg

Y placer les fichiers du dépôt.

### 2.2. Construire l'image

Depuis le répertoire contenant le Dockerfile :

       docker build --pull -t local/transmission-debian13:v2 .

Cette commande :

- vérifie si une version plus récente de l'image de base Debian Trixie est disponible ;

- réutilise les couches de construction déjà valides lorsque c'est possible ;

- installe Transmission et ses dépendances si les couches correspondantes doivent être reconstruites ;

- ajoute le point d'entrée personnalisé et le modèle de script post-téléchargement.

Pour forcer une reconstruction complète sans utiliser le cache, ajouter ponctuellement `--no-cache`.

### 2.3. Vérifier la construction

       docker image inspect local/transmission-debian13:v2

La commande doit retourner les informations de l'image.

Vérifier également qu'elle apparaît dans la liste :

       docker images local/transmission

### 2.4. Répéter sur les autres nœuds

Si plusieurs nœuds Wings peuvent héberger cet Egg, répéter les étapes précédentes sur chacun d'eux.

La présence de l'image sur un seul nœud ne suffit pas : Docker doit pouvoir trouver `local/transmission-debian13:v2` sur le nœud qui démarre effectivement le serveur.

En cas de modification du Dockerfile ou des scripts intégrés à l'image, reconstruire l'image sur chaque nœud concerné.

---

## 3. Import de l'Egg dans Pelican

Dans le panel Pelican :

1. Ouvrir la section des Eggs.

2. Importer le fichier `egg-transmission.json`.

3. Vérifier que l'Egg Transmission apparaît correctement.

Dans la définition de l'Egg, la référence à l'image Docker doit être :

       ~local/transmission:debian13:v2

Ne pas remplacer cette référence par une image Debian générique : l'image personnalisée contient les dépendances et les scripts nécessaires.

### 3.1. Récupérer l'identifiant de l'Egg

Après l'import, noter l'identifiant numérique de l'Egg affiché dans l'interface d'administration Pelican. Il sera nécessaire si le webhook facultatif est installé ; voir `WEBHOOK.md`.

---

## 4. Configuration des allocations

Chaque serveur Transmission utilise deux allocations distinctes.

| Allocation | Protocole | Utilisation |
|---|---|---|
| Allocation principale | TCP | Interface Web et API RPC |
| Allocation secondaire | TCP + UDP | Connexions BitTorrent |

Le port de l'allocation principale est fourni automatiquement par Pelican dans `SERVER_PORT`.

Le port BitTorrent doit être renseigné dans la variable `TORRENT_PORT`.

**Important :** la valeur de `TORRENT_PORT` doit correspondre exactement au numéro de port de l'allocation secondaire attribuée au serveur.

Cette allocation doit autoriser les deux protocoles, TCP et UDP.

---

## 5. Création d'un serveur Transmission

L'image Docker doit être présente sur le nœud choisi avant de commencer cette étape.

Si le webhook facultatif est utilisé, il doit être opérationnel avant la création du serveur. Voir `WEBHOOK.md`.

Lors de la création du serveur :

1. Sélectionner l'Egg Transmission.

2. Sélectionner un nœud sur lequel l'image Docker a été construite.

3. Attribuer l'allocation principale pour l'accès RPC.

4. Attribuer une allocation secondaire TCP+UDP pour BitTorrent.

5. Renseigner les variables de l'Egg.

### Variables

| Variable | Description |
|---|---|
| `RPC_USERNAME` | Identifiant de connexion à l'interface Web et à l'API |
| `RPC_PASSWORD` | Mot de passe RPC |
| `TORRENT_PORT` | Numéro de port de l'allocation secondaire |
| `DOWNLOAD_DIR` | Répertoire des téléchargements terminés |
| `INCOMPLETE_DIR` | Répertoire temporaire des téléchargements incomplets |

Les répertoires de téléchargement sont définis par défaut dans l'Egg et ne sont pas modifiables par l'utilisateur.

Le mot de passe RPC est défini séparément dans la variable `RPC_PASSWORD` de l'Egg. En pratique, il est généralement identique au mot de passe du compte Pelican, mais cela dépend de la valeur renseignée lors de la création du serveur.

## 6. Premier démarrage et vérifications

Démarrer le serveur depuis Pelican.

Dans la console, vérifier que Transmission démarre correctement et que le message de démarrage attendu apparaît :

       Serving RPC and Web requests on

Vérifier ensuite :

- que le serveur reste en état actif ;

- que l'interface RPC répond sur l'adresse IP et le port de l'allocation principale ;

- que les identifiants RPC permettent de se connecter ;

- que le port BitTorrent correspond bien à l'allocation secondaire TCP+UDP attribuée.

L'accès direct à l'interface RPC utilise le nom DNS du nœud Wings et le port de l'allocation principale :

       http://FQDN_DU_NOEUD_WINGS:PORT_RPC

La mise en place éventuelle d'un reverse proxy HTTPS est indépendante du fonctionnement de Transmission.

---

## 7. Script post-téléchargement (facultatif)

Le script post-téléchargement permet d'exécuter automatiquement une action à chaque fin de téléchargement, par exemple transférer les fichiers vers un NAS en SFTP ou FTP.

L'Egg configure Transmission pour appeler :

       /home/container/scripts/on-complete.sh

Ce fichier n'est pas créé automatiquement.

Un modèle est fourni dans le conteneur à l'emplacement :

       /usr/local/share/transmission/on-complete.example.sh

Au premier démarrage, l'entrypoint copie ce modèle dans :

       /home/container/scripts/on-complete.example.sh

### 7.1. Préparation du script

Avant de lancer les premiers téléchargements, préparer les paramètres de transfert dans le modèle fourni.

Les instructions détaillées sont disponibles dans `docs/UTILISATION.md`.

### 7.2. Installation dans le conteneur

Une fois le serveur créé et démarré, l'utilisateur peut se connecter à son serveur et copier le modèle :

       cp /home/container/scripts/on-complete.example.sh /home/container/scripts/on-complete.sh

Il doit ensuite renseigner les paramètres de transfert dans `on-complete.sh` et le rendre exécutable :

       chmod +x /home/container/scripts/on-complete.sh

Transmission appellera directement ce script à chaque fin de téléchargement.

Si `on-complete.sh` n'existe pas, Transmission fonctionne normalement ; seul l'appel du script post-téléchargement échouera lorsqu'un téléchargement sera terminé.

---

## 8. Suppression d'un serveur

La suppression d'un serveur Transmission s'effectue depuis le panel Pelican. Vérifier que les données à conserver ont été récupérées avant de supprimer le serveur.

Si le webhook facultatif est installé, il peut également envoyer à l'administrateur les instructions de nettoyage du reverse proxy et du certificat associé. Cette fonction est décrite dans `WEBHOOK.md`.

---

## 9. Mise à jour de l'image

Lorsqu'un fichier intégré à l'image Docker est modifié, reconstruire l'image sur chaque nœud Wings concerné.

**Attention :** reconstruire directement `local/transmission-debian13:v2` remplace le tag actuellement utilisé par l'Egg. Il faut donc éviter de le faire sans précaution si des serveurs de production utilisent cette image.

Pour préparer une mise à jour avec possibilité de retour arrière, commencer par sauvegarder le tag actuel :

       docker image tag local/transmission-debian13:v2 local/transmission-debian13:v2-previous

Cette commande ne copie pas l'image : elle conserve simplement un second tag pointant vers la même image.

Construire ensuite la nouvelle image :

       docker build --pull --no-cache -t local/transmission-debian13:v2 .

Dans cette procédure de mise à jour, `--no-cache` est volontaire : il force la réexécution des étapes de construction, notamment l'actualisation de l'index APT et l'installation des paquets. Pour un build courant après une simple modification du code, `docker build --pull` suffit généralement et permet de réutiliser les couches inchangées.

La nouvelle image est alors associée au tag `local/transmission-debian13:v2`. Le tag `local/transmission-debian13:v2-previous` conserve l'ancienne image.

### 9.1. Appliquer la mise à jour aux serveurs

Un conteneur déjà créé peut continuer à utiliser l'ancienne image, même si le tag Docker a été remplacé.

Il faut donc s'assurer que le conteneur du serveur est recréé pour utiliser la nouvelle image.

La procédure de recréation dépend du comportement de la version de Wings utilisée. Ne pas supprimer un conteneur de production sans avoir préalablement validé la procédure sur un serveur de test.

En particulier, ne pas utiliser `docker rm -v` : l'option `-v` peut supprimer les volumes anonymes associés au conteneur.

Les données persistantes des serveurs ne doivent pas être supprimées lors d'une mise à jour de l'image.

### 9.2. Retour arrière

Si la nouvelle image pose problème, le tag précédent peut être restauré :

       docker image tag local/transmission-debian13:v2-previous local/transmission-debian13:v2

Il faudra ensuite recréer le conteneur concerné pour qu'il utilise effectivement l'ancienne image.
