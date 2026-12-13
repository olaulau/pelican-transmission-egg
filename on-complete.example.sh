#!/bin/bash
set -Eeuo pipefail

# ============================================================
# CONFIGURATION
# ============================================================

# Protocole : sftp ou ftp
PROTOCOL="sftp"

# Serveur distant
REMOTE_HOST="192.168.2.10"
REMOTE_PORT="22"
REMOTE_USER="utilisateur"
REMOTE_PASSWORD=""

# Authentification SFTP par clé SSH
# true  : authentification par clé
# false : authentification par mot de passe
USE_SSH_KEY="true"
SSH_KEY="/home/container/.ssh/id_ed25519"
KNOWN_HOSTS="/home/container/.ssh/known_hosts"

# Répertoire distant
REMOTE_DIR="/incoming"

# Transferts simultanés
PARALLEL=2

# ============================================================
# NE RIEN MODIFIER EN DESSOUS SAUF SI NECESSAIRE
# ============================================================

log() {
    printf '%s | %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"
}

error() {
    log "ERREUR : $*"
    exit 1
}

# Vérification des caractères de contrôle
check_control_chars() {
    if [[ "$1" =~ [[:cntrl:]] ]]; then
        error "Un paramètre contient des caractères de contrôle."
    fi
}

# Échappement des valeurs pour le langage de commandes lftp
lftp_quote() {
    local value="$1"
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    value="${value//\$/\\\$}"
    value="${value//\`/\\\`}"
    printf '"%s"' "${value}"
}

# Échappement des arguments pour le shell utilisé par SSH
shell_quote() {
    local value="$1"
    value="${value//\'/\'\\\'\'}"
    printf "'%s'" "${value}"
}

# Vérification du protocole
case "${PROTOCOL}" in
    sftp)
        DEFAULT_PORT=22
        ;;
    ftp)
        DEFAULT_PORT=21
        log "ATTENTION : FTP classique ne chiffre ni les identifiants ni les données."
        ;;
    *)
        error "Protocole inconnu : ${PROTOCOL}"
        ;;
esac

# Vérification des paramètres
[ -n "${REMOTE_HOST}" ] || error "REMOTE_HOST non renseigné."
[ -n "${REMOTE_USER}" ] || error "REMOTE_USER non renseigné."

check_control_chars "${REMOTE_HOST}"
check_control_chars "${REMOTE_USER}"
check_control_chars "${REMOTE_PASSWORD}"
check_control_chars "${REMOTE_DIR}"
check_control_chars "${SSH_KEY}"
check_control_chars "${KNOWN_HOSTS}"

if ! [[ "${REMOTE_HOST}" =~ ^[A-Za-z0-9.:-]+$ ]]; then
    error "Nom d'hôte distant invalide."
fi

if [ -z "${REMOTE_PORT}" ]; then
    REMOTE_PORT="${DEFAULT_PORT}"
fi

if ! [[ "${REMOTE_PORT}" =~ ^[0-9]{1,5}$ ]]; then
    error "Port distant invalide."
fi

REMOTE_PORT=$((10#${REMOTE_PORT}))

if [ "${REMOTE_PORT}" -lt 1 ] || [ "${REMOTE_PORT}" -gt 65535 ]; then
    error "Port distant invalide."
fi

if ! [[ "${PARALLEL}" =~ ^[1-9][0-9]*$ ]] || [ "${PARALLEL}" -gt 32 ]; then
    error "PARALLEL doit être compris entre 1 et 32."
fi

if ! command -v lftp >/dev/null 2>&1; then
    error "lftp n'est pas installé."
fi

# Préparation de l'adresse distante
if [[ "${REMOTE_HOST}" == *:* ]]; then
    REMOTE_HOST_URL="[${REMOTE_HOST}]"
else
    REMOTE_HOST_URL="${REMOTE_HOST}"
fi

# Vérification de l'authentification
case "${PROTOCOL}" in
    sftp)
        if [ ! -s "${KNOWN_HOSTS}" ]; then
            error "Fichier known_hosts absent ou vide."
        fi

        if [ "${USE_SSH_KEY}" = "true" ]; then
            if [ ! -f "${SSH_KEY}" ]; then
                error "Clé privée SSH introuvable : ${SSH_KEY}"
            fi

            chmod 600 "${SSH_KEY}"

        elif [ "${USE_SSH_KEY}" = "false" ]; then
            if [ -z "${REMOTE_PASSWORD}" ]; then
                error "Mot de passe SFTP non renseigné."
            fi

            if [[ "${REMOTE_USER}" == *,* ]]; then
                error "Le nom d'utilisateur SFTP ne doit pas contenir de virgule."
            fi

            if ! command -v sshpass >/dev/null 2>&1; then
                error "sshpass n'est pas installé."
            fi

            export SSHPASS="${REMOTE_PASSWORD}"

        else
            error "USE_SSH_KEY doit valoir true ou false."
        fi

        chmod 644 "${KNOWN_HOSTS}"
        ;;

    ftp)
        if [ -z "${REMOTE_PASSWORD}" ]; then
            error "Mot de passe FTP non renseigné."
        fi

        if [[ "${REMOTE_USER}" == *,* || "${REMOTE_PASSWORD}" == *,* ]]; then
            error "Les identifiants FTP ne doivent pas contenir de virgule."
        fi
        ;;
esac

# Récupération et validation du nom du téléchargement terminé
TORRENT_DIR="${TR_TORRENT_DIR:?}"
TORRENT_NAME="${TR_TORRENT_NAME:?}"

check_control_chars "${TORRENT_DIR}"
check_control_chars "${TORRENT_NAME}"

if [ "${TORRENT_NAME}" = "." ] || \
   [ "${TORRENT_NAME}" = ".." ] || \
   [[ "${TORRENT_NAME}" == */* ]]; then
    error "Nom de torrent invalide."
fi

LOCAL_PATH="${TORRENT_DIR%/}/${TORRENT_NAME}"

if [ ! -e "${LOCAL_PATH}" ]; then
    error "Fichier ou dossier introuvable : ${LOCAL_PATH}"
fi

# Préparation du chemin distant
REMOTE_DIR="${REMOTE_DIR%/}"
REMOTE_DIR="${REMOTE_DIR:-/}"

if [ -d "${LOCAL_PATH}" ]; then
    if [ "${REMOTE_DIR}" = "/" ]; then
        REMOTE_TARGET="/${TORRENT_NAME}"
    else
        REMOTE_TARGET="${REMOTE_DIR}/${TORRENT_NAME}"
    fi
else
    REMOTE_TARGET="${REMOTE_DIR}"
fi

# Fichier temporaire contenant les commandes lftp
umask 077
LFTP_COMMANDS="$(mktemp)"
trap 'rm -f "${LFTP_COMMANDS}"' EXIT

{
    printf 'set cmd:fail-exit yes\n'
    printf 'set net:max-retries 2\n'
    printf 'set net:timeout 30\n'

    if [ "${PROTOCOL}" = "sftp" ]; then
        printf 'set sftp:auto-confirm no\n'

        if [ "${USE_SSH_KEY}" = "true" ]; then
            SSH_COMMAND="ssh -a -x -i $(shell_quote "${SSH_KEY}") -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$(shell_quote "${KNOWN_HOSTS}")"
        else
            SSH_COMMAND="sshpass -e ssh -a -x -o PreferredAuthentications=password,keyboard-interactive -o PubkeyAuthentication=no -o BatchMode=no -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$(shell_quote "${KNOWN_HOSTS}")"
        fi

        printf 'set sftp:connect-program %s\n' "$(lftp_quote "${SSH_COMMAND}")"

        printf 'open -u %s %s\n' \
            "$(lftp_quote "${REMOTE_USER}")" \
            "$(lftp_quote "sftp://${REMOTE_HOST_URL}:${REMOTE_PORT}")"
    else
        printf 'open -u %s,%s %s\n' \
            "$(lftp_quote "${REMOTE_USER}")" \
            "$(lftp_quote "${REMOTE_PASSWORD}")" \
            "$(lftp_quote "ftp://${REMOTE_HOST_URL}:${REMOTE_PORT}")"
    fi

    printf 'mkdir -p %s\n' "$(lftp_quote "${REMOTE_TARGET}")"

    if [ -d "${LOCAL_PATH}" ]; then
        printf 'mirror --reverse --verbose --continue --parallel=%s %s %s\n' \
            "${PARALLEL}" \
            "$(lftp_quote "${LOCAL_PATH}")" \
            "$(lftp_quote "${REMOTE_TARGET}")"
    else
        printf 'put -O %s %s\n' \
            "$(lftp_quote "${REMOTE_TARGET}")" \
            "$(lftp_quote "${LOCAL_PATH}")"
    fi

    printf 'bye\n'
} > "${LFTP_COMMANDS}"

log "Début de l'upload : ${TORRENT_NAME}"
log "Destination : ${PROTOCOL}://${REMOTE_HOST_URL}:${REMOTE_PORT}${REMOTE_TARGET}"

lftp -f "${LFTP_COMMANDS}"

log "Upload terminé : ${TORRENT_NAME}"