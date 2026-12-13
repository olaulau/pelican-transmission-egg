# Utilisation de Transmission

Ce document explique comment accéder à Transmission, gérer les téléchargements et configurer le transfert automatique des fichiers vers un NAS ou un serveur distant.

## 1. Informations de connexion

Après l'installation et la configuration du serveur par l'administrateur, vous recevez les informations suivantes :

| Information | Utilisation |
|---|---|
| URL HTTPS | Accès à l'interface Web Transmission |
| Adresse IP et port RPC | Accès direct à l'interface, sans reverse proxy |
| Identifiant RPC | Authentification à Transmission |
| Mot de passe RPC | Authentification à Transmission |
| Port BitTorrent | Port TCP et UDP utilisé pour les échanges BitTorrent |
| Hôte et port SFTP | Accès aux fichiers du serveur |
| Identifiant SFTP | Authentification SFTP |

Le mot de passe RPC est indépendant du mot de passe de votre compte Pelican.

### Accès à l'interface Web

Utilisez de préférence l'adresse HTTPS communiquée par l'administrateur.

L'accès direct peut également être utilisé :

```text
http://IP_DU_SERVEUR:PORT_RPC
```

Saisissez ensuite vos identifiants RPC.

## 2. Gestion des téléchargements

L'interface Web permet notamment de :

- ajouter des fichiers `.torrent` ;
- ajouter des liens magnet ;
- consulter la progression des téléchargements ;
- mettre en pause ou reprendre un téléchargement ;
- supprimer un torrent ;
- choisir les fichiers à télécharger lorsque le torrent le permet.

Les fichiers sont stockés dans :

```text
/home/container/downloads
```

Les téléchargements incomplets sont temporairement placés dans :

```text
/home/container/downloads/incomplete
```

Une fois le téléchargement terminé, les fichiers sont déplacés vers le répertoire principal des téléchargements selon le fonctionnement de Transmission.

## 3. Accès aux fichiers par SFTP

Vous pouvez accéder aux fichiers téléchargés avec un client SFTP, par exemple :

- WinSCP ;
- FileZilla ;
- Cyberduck ;
- un client SFTP en ligne de commande.

Utilisez les informations SFTP communiquées par l'administrateur :

- hôte ;
- port ;
- identifiant ;
- mot de passe.

Le SFTP permet de consulter, télécharger et gérer les fichiers auxquels votre compte a accès.

Le SFTP est indépendant de l'accès RPC à Transmission.

## 4. Transfert automatique vers un NAS ou un serveur distant

Un script post-téléchargement peut transférer automatiquement les fichiers terminés vers un NAS ou un serveur distant.

Le script est facultatif : Transmission fonctionne normalement sans lui.

### 4.1. Préparer le script

Au premier démarrage, un modèle est disponible ici :

```text
/home/container/scripts/on-complete.example.sh
```

Copiez-le sous le nom attendu par Transmission :

```bash
cp /home/container/scripts/on-complete.example.sh \
   /home/container/scripts/on-complete.sh
```

Le fichier `on-complete.sh` est celui qui sera exécuté à la fin de chaque téléchargement.

Ne modifiez pas le fichier `on-complete.example.sh` si vous souhaitez conserver une copie propre du modèle.

### 4.2. Choisir le protocole

Le modèle prend en charge deux protocoles :

- **SFTP** : transfert chiffré, recommandé.
- **FTP** : transfert non chiffré, à réserver à un réseau de confiance.

Dans le script, choisissez le protocole :

```bash
PROTOCOL="sftp"
```

Renseignez ensuite les paramètres de connexion :

```bash
REMOTE_HOST="192.168.2.10"
REMOTE_PORT="22"
REMOTE_USER="utilisateur"
REMOTE_DIR="/incoming"
```

Adaptez ces valeurs à votre NAS ou serveur distant.

### 4.3. Authentification SFTP par clé SSH

C'est la méthode recommandée.

Le script utilise par défaut :

```bash
USE_SSH_KEY="true"
SSH_KEY="/home/container/.ssh/id_ed25519"
KNOWN_HOSTS="/home/container/.ssh/known_hosts"
```

Il faut :

1. générer une paire de clés SSH ;
2. installer la clé publique sur le NAS ou le serveur distant ;
3. placer la clé privée dans le répertoire `.ssh` du conteneur ;
4. renseigner les clés d'hôtes du serveur distant dans `known_hosts`.

Le fichier `known_hosts` doit contenir la clé d'hôte correspondant au serveur distant. Il ne faut pas désactiver la vérification de cette clé pour contourner une erreur de connexion.

Les permissions attendues sont restrictives :

```bash
chmod 700 /home/container/.ssh
chmod 600 /home/container/.ssh/id_ed25519
chmod 644 /home/container/.ssh/known_hosts
```

La clé privée ne doit jamais être communiquée à un tiers ni intégrée à un script.

## Configuration de `known_hosts` pour les transferts SFTP

Le script `on-complete.sh` utilise SSH pour établir une connexion SFTP sécurisée vers le NAS ou le serveur distant. Pour éviter les demandes interactives de confirmation de clé SSH, le serveur distant doit être référencé dans le fichier `known_hosts` du conteneur Transmission.

Le fichier utilisé est :

```text
/home/container/.ssh/known_hosts
```

### Méthode 1 : récupérer les clés directement depuis le NAS (recommandée)

Si vous êtes déjà connecté en SSH au NAS, vous pouvez récupérer directement ses clés publiques d'hôte. Cette méthode évite de dépendre de `ssh-keyscan` et permet de récupérer les clés réellement configurées sur le serveur.

Depuis votre session SSH sur le NAS, affichez les empreintes des clés disponibles :

```bash
for key in /etc/ssh/ssh_host_*_key.pub; do
    [ -f "$key" ] && ssh-keygen -lf "$key"
done
```

Repérez notamment la clé ED25519, généralement présente sur les installations récentes.

Affichez ensuite la clé publique à ajouter :

```bash
cat /etc/ssh/ssh_host_ed25519_key.pub
```

Copiez la ligne complète affichée. Elle commence généralement par `ssh-ed25519`.

Dans le conteneur Transmission, ajoutez-la au fichier `known_hosts` en utilisant le nom DNS ou l'adresse IP réellement utilisé par le script pour joindre le NAS :

```bash
echo 'ssh-ed25519 AAAA... commentaire' | ssh-keygen -H -f /home/container/.ssh/known_hosts
```

**Important :** cette commande ne convient pas pour ajouter directement une clé publique brute : `ssh-keygen -H` sert à hacher les noms d'hôtes d'un fichier `known_hosts`. Il faut donc d'abord construire une entrée au format attendu :

```bash
echo 'nas.example.net ssh-ed25519 AAAA... commentaire' >> /home/container/.ssh/known_hosts
```

Remplacez `nas.example.net` par le nom d'hôte utilisé dans `REMOTE_HOST` dans votre script.

Si vous utilisez une adresse IP pour la connexion, ajoutez également une entrée avec cette adresse :

```bash
echo '192.0.2.10 ssh-ed25519 AAAA... commentaire' >> /home/container/.ssh/known_hosts
```

Enfin, protégez le fichier :

```bash
chmod 600 /home/container/.ssh/known_hosts
```

### Méthode 2 : récupérer une clé avec `ssh-keyscan`

Si vous ne disposez pas d'un accès SSH au NAS, vous pouvez récupérer sa clé publique depuis le conteneur Transmission :

```bash
ssh-keyscan -H -p 22 nas.example.net >> /home/container/.ssh/known_hosts
```

Adaptez le nom d'hôte et le port SSH si nécessaire.

**Attention :** `ssh-keyscan` ne vérifie pas l'authenticité de la clé récupérée. Il est recommandé de comparer son empreinte avec celle affichée directement sur le NAS avant de lui faire confiance.

### Méthode 3 : réutiliser le `known_hosts` de votre ordinateur

Si votre ordinateur connaît déjà le NAS et possède une entrée vérifiée dans `~/.ssh/known_hosts`, vous pouvez extraire cette entrée :

```bash
ssh-keygen -F nas.example.net -f ~/.ssh/known_hosts
```

Copiez le résultat dans `/home/container/.ssh/known_hosts` du conteneur Transmission.

### Vérification

Depuis le conteneur Transmission, testez la connexion sans autoriser de confirmation interactive :

```bash
ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -p 22 user@nas.example.net
```

Adaptez le nom d'hôte, le port et l'utilisateur à votre configuration.

Le fichier `known_hosts` doit être présent dans le conteneur Transmission, et non simplement sur l'hôte Docker ou votre ordinateur.

### 4.4. Authentification SFTP par mot de passe

Il est également possible d'utiliser un mot de passe :

```bash
USE_SSH_KEY="false"
REMOTE_PASSWORD="mot_de_passe"
```

Cette méthode nécessite `sshpass`, déjà présent dans l'image Docker.

La clé d'hôte du serveur distant doit toujours être renseignée dans `known_hosts` : la vérification stricte reste activée.

### 4.5. Authentification FTP

Pour utiliser FTP classique :

```bash
PROTOCOL="ftp"
REMOTE_PASSWORD="mot_de_passe"
```

Le port FTP habituel est 21.

**Attention :** FTP classique ne chiffre ni les identifiants ni les données transférées. Préférez SFTP dès que possible.

### 4.6. Répertoire distant et transferts parallèles

Le paramètre :

```bash
REMOTE_DIR="/incoming"
```

définit le répertoire de destination sur le serveur distant.

Le nombre de transferts parallèles est configurable :

```bash
PARALLEL=2
```

Augmenter cette valeur peut accélérer les transferts, mais augmente aussi la charge réseau et disque du serveur distant.

### 4.7. Rendre le script exécutable

Après configuration :

```bash
chmod +x /home/container/scripts/on-complete.sh
```

Transmission exécutera automatiquement ce script à la fin d'un téléchargement.

Le script reçoit notamment les variables d'environnement Transmission suivantes :

- `TR_TORRENT_NAME` : nom du torrent ;
- `TR_TORRENT_DIR` : répertoire contenant les fichiers téléchargés.

Le transfert porte sur le contenu du torrent terminé.

### 4.8. Consulter les journaux

Les journaux du conteneur sont stockés dans :

```text
/home/container/logs
```

Les messages du script post-téléchargement permettent notamment de repérer les erreurs de connexion ou de transfert.

En cas de problème, vérifiez dans cet ordre :

1. l'adresse et le port du serveur distant ;
2. les identifiants ;
3. la clé SSH et le fichier `known_hosts`, si vous utilisez SFTP ;
4. les permissions du répertoire distant ;
5. la disponibilité du NAS ou du serveur distant.

## 5. Conseils

- Utilisez SFTP plutôt que FTP classique.
- Conservez une copie de sauvegarde de votre script personnalisé.
- Ne partagez jamais votre clé privée SSH.
- Vérifiez régulièrement l'espace disponible sur votre NAS et sur le serveur Transmission.
- Évitez de modifier les paramètres internes de Transmission sans savoir quelles conséquences cela peut avoir sur le fonctionnement du serveur.

## Mises à jour

Les mises à jour de Transmission et de son environnement sont effectuées par l'administrateur du service. Elles ne nécessitent aucune intervention de l'utilisateur et préservent les données stockées dans les répertoires persistants du serveur.