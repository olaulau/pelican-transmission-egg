# Pelican Transmission Egg

Egg Pelican permettant de déployer **Transmission** dans un conteneur Docker basé sur Debian 13.

L'image Docker personnalisée intègre Transmission, ses dépendances et un script d'initialisation qui configure automatiquement le daemon à partir des variables fournies par Pelican.

## Fonctionnalités

- Transmission Daemon avec interface Web et API RPC.
- Image Docker personnalisée basée sur Debian 13.
- Configuration automatique des ports RPC et BitTorrent.
- Stockage persistant des téléchargements.
- Accès aux fichiers via SFTP.
- Script post-téléchargement facultatif pour transférer les fichiers vers un NAS ou un serveur distant, via SFTP ou FTP.
- Webhook d'administration facultatif pour notifier les créations et suppressions de serveurs.

## Installation

La construction de l'image Docker est obligatoire sur chaque nœud Wings susceptible d'héberger un serveur utilisant cet Egg.

Consulter [docs/INSTALL.md](docs/INSTALL.md) pour la procédure complète.

## Utilisation

La configuration de Transmission, l'accès SFTP et le transfert automatique vers un NAS sont expliqués dans :

[docs/UTILISATION.md](docs/UTILISATION.md)

## Structure du dépôt

```text
.
├── Dockerfile
├── egg-transmission.json
├── transmission-entrypoint
├── on-complete.example.sh
├── management/
│   ├── config.example.php
│   └── ...
└── docs/
    ├── INSTALL.md
    └── UTILISATION.md
```

## Licence

Ce projet est distribué sous licence [GNU General Public License v3.0](LICENSE).