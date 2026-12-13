<?php

$projectDir = dirname(__DIR__);

return [

    /*
     * Répertoires du projet
     */
    'paths' => [
        'root' => $projectDir,
        'data' => $projectDir . '/management/data',
        'logs' => $projectDir . '/management/logs',
    ],

    /*
     * Pelican Panel
     */
    'pelican' => [
        'url' => 'https://pelican.sancho.d-l.fr',
        'api_key' => 'A_COMPLETER',
        'egg_id' => 'A REMPLIR APRES CREATION',
    ],

    /*
     * Domaines
     *
     * Exemple : nom-du-serveur.sancho.d-l.fr
     */
    'domain' => [
        'base' => 'sancho.d-l.fr',
        'scheme' => 'https',
    ],

    /*
     * Reverse proxy Apache
     *
     * localhost si Apache et Wings sont sur le même serveur.
     */
    'apache' => [
        'proxy_target' => 'localhost',
    ],

    /*
     * Authentification du webhook
     *
     * À configurer également dans Pelican.
     */
    'webhook' => [
        'event_header' => 'X-Webhook-Event',
        'secret_header' => 'X-Pelican-Webhook-Token',
        'secret' => 'A_COMPLETER_AVEC_UN_SECRET_ALEATOIRE',
        'max_body_size' => 2097152,
    ],

    /*
     * Mode debug
     *
     * Activé : journalise les informations détaillées des requêtes
     * acceptées et de leur traitement, notamment les échanges avec
     * l'API Pelican et les résultats des opérations.
     *
     * Désactivé : conserve uniquement les journaux habituels.
     *
     * Attention : les journaux de debug peuvent contenir des
     * informations sensibles. Leur accès doit rester restreint.
     */
    'debug' => [
        'enabled' => false,
    ],

    /*
     * Let's Encrypt
     */
    'certbot' => [
        'email' => 'A_COMPLETER',
    ],

    /*
     * Envoi des emails
     *
     * Script existant :
     * /usr/lib/zabbix/alertscripts/mailjet.sh
     *
     * Arguments : destinataire, sujet, corps
     */
    'mail' => [
        'admin_email' => 'A_COMPLETER',
        'script' => '/usr/lib/zabbix/alertscripts/mailjet.sh',
        'subject_prefix' => '[Pelican]',
    ],

    'documentation' => [
        'usage_url' => 'https://github.com/olaulau/pelican-transmission-egg/blob/main/docs/UTILISATION.md',
    ],

    /*
     * API
     */
    'api' => [
        'timeout' => 15,
    ],

    /*
     * Traitement des événements
     */
    'processing' => [
        'lock_file' => $projectDir . '/management/data/webhook.lock',
        'log_file' => $projectDir . '/management/logs/webhook.log',
    ],

];
