
# Webhook d'administration Pelican / Transmission

Le webhook est entièrement facultatif. Il automatise les notifications e-mail liées à l'installation et à la suppression des serveurs Transmission. Il ne configure jamais Apache ou Certbot lui-même et ne nécessite aucun privilège root.

Sans le webhook, Transmission fonctionne normalement ; les opérations d'administration et la transmission des informations de connexion doivent simplement être réalisées manuellement.

## 1. Fonctionnement

Lorsqu'un serveur Transmission a terminé son installation, le webhook envoie deux e-mails à l'administrateur :

1. Un e-mail avec l'URL de test directe de Transmission, sur le domaine Wings et le port RPC. Cette URL permet de vérifier que l'instance fonctionne avant la création du reverse proxy.
2. Les commandes nécessaires à la configuration manuelle du reverse proxy Apache et du certificat Let's Encrypt, ainsi qu'un second e-mail contenant les informations à transmettre à l'utilisateur.

L'administrateur doit d'abord tester l'accès direct, vérifier l'interface et les identifiants RPC, puis créer le reverse proxy et le certificat. Il vérifie ensuite l'URL HTTPS avant de transmettre le second e-mail à l'utilisateur.

Lors de la suppression d'un serveur géré, le webhook envoie également à l'administrateur les commandes de nettoyage du reverse proxy et du certificat.

Le webhook ne configure aucun élément du système et ne lance aucune commande root.

## 2. Préparation des fichiers

Le serveur hébergeant le webhook doit disposer de :

- PHP avec les extensions `curl` et `json` ;
- un accès HTTPS au panel Pelican ;
- une clé API Application Pelican ;
- un script d'envoi d'e-mails `mailjet.sh` fonctionnel.

Le webhook peut être hébergé sur une machine différente du panel Pelican et des nœuds Wings.

Copier le répertoire `management/` complet sur le serveur qui hébergera le webhook. Les fichiers de configuration, journaux et données internes ne doivent pas être accessibles publiquement.

Copier le fichier de configuration exemple :

```bash
cp management/config.example.php management/config.php
```

Créer les répertoires nécessaires et attribuer les droits à l'utilisateur exécutant PHP. Exemple avec Apache et PHP exécuté sous `www-data`, depuis le répertoire parent contenant `management/` :

```bash
mkdir -p management/data management/logs
chown -R www-data:www-data management/data management/logs
chmod 0750 management/data management/logs
```

Adapter l'utilisateur et le groupe si nécessaire.

## 3. Configuration

Modifier `management/config.php` et renseigner les paramètres nécessaires :

| Paramètre | Description |
|---|---|
| `pelican.url` | URL du panel Pelican |
| `pelican.api_key` | Clé API Application Pelican |
| `pelican.egg_id` | Identifiant numérique de l'Egg Transmission |
| `domain.base` | Domaine utilisé pour les sous-domaines des serveurs |
| `webhook.secret_header` | Nom du header HTTP contenant le secret |
| `webhook.secret` | Secret aléatoire partagé |
| `certbot.email` | Adresse utilisée pour les certificats Let's Encrypt |
| `mail.admin_email` | Adresse de l'administrateur recevant les notifications |
| `mail.script` | Chemin du script d'envoi des e-mails |
| `documentation.usage_url` | URL publique de la documentation utilisateur |

Le script d'envoi d'e-mails utilisé par défaut est `/usr/lib/zabbix/alertscripts/mailjet.sh`. Il doit être exécutable et accepter les arguments suivants :

```text
mailjet.sh destinataire sujet corps
```

### Génération du secret

Générer un secret aléatoire avec OpenSSL :

```bash
openssl rand -hex 32
```

Copier la valeur obtenue dans `webhook.secret`. La même valeur devra être renseignée dans la configuration du webhook Pelican, dans le header HTTP correspondant.

Exemple de configuration de la section `webhook` :

```php
'webhook' => [
    'event_header' => 'X-Webhook-Event',
    'secret_header' => 'X-Pelican-Webhook-Token',
    'secret' => 'COLLER_ICI_LE_SECRET_GENERE',
    'max_body_size' => 2097152,
],
```

### Mode debug

Le mode debug est désactivé par défaut. Pour l'activer, ajouter cette section au niveau principal de `config.php` :

```php
'debug' => [
    'enabled' => true,
],
```

Pour le désactiver :

```php
'debug' => [
    'enabled' => false,
],
```

Le mode debug ne concerne que les requêtes qui ont passé l'authentification et dont l'événement est pris en charge (`updated: Server` ou `deleted: Server`). Il ajoute aux journaux :

- le contenu de l'événement reçu, après masquage des champs sensibles ;
- l'identifiant du serveur, son Egg, son état et la présence de `installed_at` ;
- les appels à l'API Pelican, leurs codes HTTP, la taille des réponses et les erreurs cURL ;
- la structure des réponses API, après masquage des mots de passe, secrets, tokens et clés API ;
- les données du serveur retenues pour les notifications (nom DNS, ports, nœud, utilisateur) ;
- les tentatives d'envoi des e-mails, leur code de retour ainsi que les sorties standard et d'erreur du script d'envoi ;
- les erreurs PHP rencontrées et la durée du traitement.

Les journaux peuvent contenir des informations opérationnelles et personnelles (adresses e-mail, noms d'utilisateur, adresses IP, noms de serveurs). Ils doivent rester protégés et ne pas être exposés par le serveur web. Le masquage automatique des champs sensibles est une précaution, pas une raison pour rendre les journaux publics.

Désactiver le debug après la période de diagnostic : les journaux deviennent plus volumineux.

## 4. Création du webhook dans Pelican

Dans le panel Pelican, créer un webhook et configurer les événements suivants :

- `updated: Server`
- `deleted: Server`

L'URL de destination doit être celle du véritable point d'entrée PHP, par exemple :

```text
https://webhook.votre-domaine/management/webhook.php
```

Le webhook utilise le header d'événement `X-Webhook-Event` et exige également le header secret défini dans `webhook.secret_header`.

**Attention :** la prise en charge effective de l'ajout d'un header HTTP personnalisé par Pelican doit être vérifiée sur la version utilisée. Tant que Pelican ne transmet pas le header secret attendu, le webhook rejettera les requêtes. Ne pas désactiver cette authentification pour contourner le problème.

L'événement `created: Server` n'est pas utilisé pour les notifications d'installation. C'est l'événement `updated: Server`, émis après une mise à jour de l'état du serveur, qui permet au webhook de vérifier si l'installation est terminée.

## 5. Exposition HTTPS du webhook

Créer un VirtualHost Apache dédié au webhook, sur un domaine ou sous-domaine de ton choix. Il doit permettre d'accéder au véritable fichier `management/webhook.php`.

Il s'agit d'un VirtualHost distinct :

- du VirtualHost du panel Pelican ;
- des VirtualHosts qui seront créés ultérieurement pour les serveurs Transmission.

Configurer ensuite le certificat HTTPS avec Certbot. L'URL publique doit correspondre exactement à celle renseignée dans Pelican.

Ne pas exposer publiquement `config.php`, les journaux ou les données internes du webhook. Seul le point d'entrée nécessaire doit être accessible.

## 6. Vérification et diagnostic

Vérifier les points suivants :

1. Le webhook est accessible en HTTPS.
2. L'API Pelican répond correctement avec la clé API configurée.
3. Le script `mailjet.sh` fonctionne.
4. Les répertoires de données et de journaux sont accessibles en écriture par PHP.
5. Les headers envoyés par Pelican correspondent à ceux attendus par le webhook.

### Comprendre les résultats d'installation

Le webhook ne lance pas l'installation et ne reçoit pas nécessairement son journal complet. Il réagit aux événements transmis par Pelican et aux informations qu'il peut ensuite récupérer via l'API Application.

À la réception d'un événement `updated: Server` concernant l'Egg configuré, le webhook interroge aussi l'API Application Pelican pour récupérer l'état actuel du serveur. Il s'appuie sur les champs `status` et `installed_at` de cette réponse (et conserve les valeurs de l'événement comme solution de repli).

- si `status=install_failed` ou `status=reinstall_failed`, le webhook consigne l'échec et n'envoie pas les e-mails de configuration ;
- si `installed_at` est absent, l'installation n'est pas considérée comme terminée : le webhook consigne l'état reçu et attend un événement ultérieur ;
- si `installed_at` est renseigné et qu'aucun échec n'est signalé, le webhook valide les allocations et les variables Transmission, puis tente d'envoyer les deux e-mails.

Le script `mailjet.sh` est exécuté localement. Le webhook peut donc enregistrer son code de retour et ses sorties standard/erreur. Un code de retour nul indique que le script d'envoi s'est terminé sans signaler d'erreur ; cela ne constitue pas une confirmation de lecture du message ni une preuve de livraison finale par le fournisseur de messagerie.

**Limite importante :** le webhook ne récupère pas actuellement les logs d'installation de Wings/Docker et ne peut donc pas fournir le détail interne d'un échec si Pelican ne le transmet pas dans l'événement ou dans les données accessibles via l'API. Pour investiguer un échec non détaillé, consulter également la console du serveur, les journaux Wings et les journaux Docker sur le nœud concerné.

### Alertes sur les crashs

La détection et la notification des crashs après installation ne sont pas encore implémentées. Il faut distinguer l'état administratif du serveur (`status`, utilisé notamment pour l'installation et ses échecs) de l'état réel du conteneur, que Pelican récupère auprès de Wings. Un crash du processus Transmission ne déclenche donc pas nécessairement un événement `updated: Server`. Une future alerte devra s'appuyer sur un mécanisme dédié : surveillance périodique de l'état runtime via Pelican/Wings, ou exploitation d'un événement d'activité adapté si la version utilisée en fournit un.

## 7. Notifications et suppression

Après une installation reconnue comme terminée, le webhook envoie les deux e-mails à l'adresse administrateur configurée. L'administrateur teste d'abord l'URL directe indiquée dans le premier e-mail, puis applique les commandes Apache/Certbot et vérifie l'URL HTTPS. Il transmet ensuite le second e-mail à l'utilisateur.

Lorsqu'un serveur Transmission géré est supprimé dans Pelican, l'événement `deleted: Server` permet au webhook d'envoyer les commandes de nettoyage à l'administrateur. Le webhook ne supprime lui-même aucun VirtualHost ni certificat.

Le webhook ne doit jamais être exécuté avec des privilèges root.
