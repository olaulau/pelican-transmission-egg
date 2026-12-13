
<?php

$config = require __DIR__ . '/config.php';

$requestLogContext = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN',
    'ip' => $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN',
    'event' => requestHeader('X-Webhook-Event') ?? 'non communiqué',
];

function logMessage(array $config, string $message): void
{
    $file = $config['processing']['log_file'];

    if (!is_dir(dirname($file))) {
        if (!mkdir(dirname($file), 0750, true) && !is_dir(dirname($file))) {
            error_log('[Pelican webhook] Impossible de créer le répertoire de logs.');
            return;
        }
    }

    if (file_put_contents(
        $file,
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    ) === false) {
        error_log('[Pelican webhook] Impossible d’écrire dans le fichier de logs.');
    }
}

function debugEnabled(array $config): bool
{
    return ($config['debug']['enabled'] ?? false) === true;
}

function redactDebugData($value, string $key = '')
{
    if (preg_match('/password|passwd|secret|token|api[_-]?key|authorization|credential/i', $key)) {
        return '[MASQUÉ]';
    }

    if (!is_array($value)) {
        return $value;
    }

    $redacted = [];
    $variableName = (string) ($value['env_variable'] ?? $value['name'] ?? '');
    $sensitiveVariable = preg_match('/password|passwd|secret|token|api[_-]?key|credential/i', $variableName) === 1;

    foreach ($value as $childKey => $childValue) {
        if ($sensitiveVariable && in_array((string) $childKey, ['value', 'server_value', 'default_value'], true)) {
            $redacted[$childKey] = '[MASQUÉ]';
        } else {
            $redacted[$childKey] = redactDebugData($childValue, (string) $childKey);
        }
    }

    return $redacted;
}

function debugLog(array $config, string $message, $data = null): void
{
    if (!debugEnabled($config)) {
        return;
    }

    if ($data !== null) {
        $encoded = json_encode(
            redactDebugData($data),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        $message .= ' données=' . ($encoded !== false ? $encoded : '[encodage impossible]');
    }

    logMessage($config, '[DEBUG] ' . $message);
}

function requestHeader(string $name): ?string
{
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $header => $value) {
            if (strcasecmp($header, $name) === 0) {
                return trim($value);
            }
        }
    }

    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

    return isset($_SERVER[$key]) ? trim($_SERVER[$key]) : null;
}

function requestLogContext(): string
{
    global $requestLogContext;

    return 'IP=' . $requestLogContext['ip']
        . ' méthode=' . $requestLogContext['method']
        . ' événement=' . $requestLogContext['event'];
}

function respond(int $status, string $message): void
{
    global $config;

    logMessage(
        $config,
        requestLogContext()
        . ' HTTP=' . $status
        . ' résultat=' . $message
    );

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode([
        'success' => $status >= 200 && $status < 300,
        'message' => $message,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    exit;
}

logMessage($config, 'Requête reçue : ' . requestLogContext());

function executeProcess(array $command, string $input = ''): array
{
    $stdoutFile = tempnam(sys_get_temp_dir(), 'pelican-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'pelican-err-');

    if ($stdoutFile === false || $stderrFile === false) {
        if ($stdoutFile !== false) {
            unlink($stdoutFile);
        }

        if ($stderrFile !== false) {
            unlink($stderrFile);
        }

        throw new RuntimeException('Impossible de créer les fichiers temporaires du processus.');
    }

    try {
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Impossible de lancer le processus.');
        }

        $offset = 0;
        $inputLength = strlen($input);

        while ($offset < $inputLength) {
            $written = fwrite($pipes[0], substr($input, $offset));

            if ($written === false || $written === 0) {
                fclose($pipes[0]);
                proc_terminate($process);
                proc_close($process);

                throw new RuntimeException('Impossible d’envoyer les données au processus.');
            }

            $offset += $written;
        }

        fclose($pipes[0]);

        $exitCode = proc_close($process);

        $stdout = file_get_contents($stdoutFile);
        $stderr = file_get_contents($stderrFile);

        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Impossible de lire les sorties du processus.');
        }

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    } finally {
        unlink($stdoutFile);
        unlink($stderrFile);
    }
}

function apiGet(array $config, string $endpoint): array
{
    $url = rtrim($config['pelican']['url'], '/') . '/api/application/' . ltrim($endpoint, '/');

    debugLog($config, 'Appel API Pelican : GET ' . $url);

    $curl = curl_init($url);

    if ($curl === false) {
        throw new RuntimeException('Impossible d’initialiser cURL.');
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Authorization: Bearer ' . $config['pelican']['api_key'],
        ],
        CURLOPT_TIMEOUT => $config['api']['timeout'],
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);

    $response = curl_exec($curl);
    $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);

    curl_close($curl);

    debugLog($config, 'Réponse API Pelican : HTTP ' . $httpCode . ', taille=' . ($response === false ? 0 : strlen($response)) . ' octets, erreur cURL=' . ($error !== '' ? $error : 'aucune'));

    if ($response === false || $httpCode !== 200) {
        throw new RuntimeException(
            'API Pelican : HTTP ' . $httpCode . ($error !== '' ? ' - ' . $error : '')
        );
    }

    $data = json_decode($response, true);

    if (!is_array($data)) {
        throw new RuntimeException('Réponse API Pelican invalide.');
    }

    debugLog($config, 'Structure de la réponse API Pelican', $data);

    return $data;
}

function sendMail(
    array $config,
    string $recipient,
    string $subject,
    string $body,
    string $mailType = 'non précisé'
): bool {
    $script = $config['mail']['script'];

    logMessage(
        $config,
        'Envoi e-mail [' . $mailType . '] : destinataire=' . $recipient
        . ' sujet=' . $subject
    );

    if (!is_executable($script)) {
        logMessage($config, 'ÉCHEC e-mail [' . $mailType . '] : script introuvable ou non exécutable : ' . $script);
        return false;
    }

    try {
        $process = executeProcess([
            $script,
            $recipient,
            $subject,
            $body,
        ]);

        $stdout = trim($process['stdout']);
        $stderr = trim($process['stderr']);

        logMessage(
            $config,
            'Résultat e-mail [' . $mailType . '] : exit_code=' . $process['exit_code']
            . ' stdout=' . json_encode($stdout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . ' stderr=' . json_encode($stderr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        if ($process['exit_code'] !== 0) {
            logMessage($config, 'ÉCHEC envoi e-mail [' . $mailType . '].');
            return false;
        }

        logMessage($config, 'Succès commande e-mail [' . $mailType . '] : code retour 0.');
        return true;

    } catch (Throwable $exception) {
        logMessage(
            $config,
            'ERREUR lancement e-mail [' . $mailType . '] : ' . $exception->getMessage()
        );

        return false;
    }
}

function validateHostname(string $hostname): bool
{
    if (
        $hostname === ''
        || strlen($hostname) > 253
        || !preg_match('/^[a-z0-9.-]+$/', $hostname)
    ) {
        return false;
    }

    foreach (explode('.', $hostname) as $label) {
        if (
            $label === ''
            || strlen($label) > 63
            || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)
        ) {
            return false;
        }
    }

    return true;
}

function buildHostname(array $config, string $serverName): string
{
    /*
     * Le nom du serveur Pelican devient le premier label DNS.
     *
     * Les caractères non alphanumériques sont remplacés par des tirets.
     * Les tirets consécutifs et les tirets en début/fin sont supprimés.
     */
    $label = strtolower($serverName);
    $label = preg_replace('/[^a-z0-9]+/', '-', $label);

    if ($label === null) {
        throw new RuntimeException('Impossible de normaliser le nom du serveur.');
    }

    $label = trim($label, '-');

    if ($label === '') {
        throw new RuntimeException('Le nom du serveur ne permet pas de construire un nom DNS.');
    }

    /*
     * Un label DNS ne peut pas dépasser 63 caractères.
     */
    $label = rtrim(substr($label, 0, 63), '-');

    if ($label === '') {
        throw new RuntimeException('Nom DNS du serveur invalide.');
    }

    $baseDomain = strtolower(trim($config['domain']['base'], '.'));

    if (!validateHostname($baseDomain)) {
        throw new RuntimeException('Domaine de base invalide.');
    }

    $hostname = $label . '.' . $baseDomain;

    if (!validateHostname($hostname)) {
        throw new RuntimeException('Nom DNS invalide ou trop long.');
    }

    return $hostname;
}

function buildLegacyHostname(array $config, string $username, string $identifier): string
{
    /*
     * Compatibilité avec les anciens marqueurs :
     * username-identifier.sancho.d-l.fr
     */
    $usernameLabel = strtolower(preg_replace('/[^a-zA-Z0-9-]/', '-', $username));
    $identifierLabel = strtolower($identifier);

    $usernameLabel = trim(preg_replace('/-+/', '-', $usernameLabel), '-');

    if (
        $usernameLabel === ''
        || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $identifierLabel)
    ) {
        throw new RuntimeException('Impossible de reconstruire l’ancien nom DNS du serveur.');
    }

    $label = $usernameLabel . '-' . $identifierLabel;
    $baseDomain = strtolower(trim($config['domain']['base'], '.'));

    if (
        strlen($label) > 63
        || !validateHostname($baseDomain)
    ) {
        throw new RuntimeException('Ancien nom DNS invalide.');
    }

    $hostname = $label . '.' . $baseDomain;

    if (!validateHostname($hostname)) {
        throw new RuntimeException('Ancien nom DNS invalide ou trop long.');
    }

    return $hostname;
}

function sameIp(string $first, string $second): bool
{
    $firstBinary = inet_pton($first);
    $secondBinary = inet_pton($second);

    return $firstBinary !== false
        && $secondBinary !== false
        && $firstBinary === $secondBinary;
}

function formatHostForUrl(string $host): string
{
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return '[' . $host . ']';
    }

    return $host;
}

function buildServerData(array $config, array $server): array
{
    $attributes = $server['attributes'] ?? [];
    $relationships = $attributes['relationships'] ?? [];

    if ((int) ($attributes['egg'] ?? 0) !== (int) $config['pelican']['egg_id']) {
        throw new RuntimeException('Ce serveur ne correspond pas à l’Egg Transmission configuré.');
    }

    $environment = $attributes['container']['environment'] ?? [];
    $user = $relationships['user']['attributes'] ?? [];
    $node = $relationships['node']['attributes'] ?? [];
    $allocations = $relationships['allocations']['data'] ?? [];

    $username = $user['username'] ?? '';
    $identifier = $attributes['identifier'] ?? '';
    $name = $attributes['name'] ?? $identifier;
    $email = $user['email'] ?? '';

    if (
        $username === ''
        || $identifier === ''
        || $name === ''
        || $email === ''
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        throw new RuntimeException('Informations utilisateur ou serveur incomplètes.');
    }

    $rpcUsername = $environment['RPC_USERNAME'] ?? '';
    $rpcPassword = $environment['RPC_PASSWORD'] ?? '';
    $torrentPortValue = $environment['TORRENT_PORT'] ?? null;

    if (
        !is_string($rpcUsername)
        || $rpcUsername === ''
        || !is_string($rpcPassword)
        || $rpcPassword === ''
        || (!is_string($torrentPortValue) && !is_int($torrentPortValue))
        || !preg_match('/^[0-9]{1,5}$/D', (string) $torrentPortValue)
    ) {
        throw new RuntimeException('Variables Transmission manquantes ou invalides.');
    }

    $torrentPort = (int) $torrentPortValue;

    if ($torrentPort < 1 || $torrentPort > 65535) {
        throw new RuntimeException('Port BitTorrent invalide.');
    }

    $allocationId = (int) ($attributes['allocation'] ?? 0);
    $rpcAllocation = null;
    $torrentAllocation = null;

    foreach ($allocations as $allocation) {
        $allocation = $allocation['attributes'] ?? [];

        if ((int) ($allocation['id'] ?? 0) === $allocationId) {
            $rpcAllocation = $allocation;
        }

        if (
            (int) ($allocation['port'] ?? 0) === $torrentPort
            && !empty($allocation['assigned'])
        ) {
            $torrentAllocation = $allocation;
        }
    }

    if (!$rpcAllocation || empty($rpcAllocation['assigned'])) {
        throw new RuntimeException('Allocation RPC principale introuvable ou non attribuée.');
    }

    if (!$torrentAllocation) {
        throw new RuntimeException('Allocation BitTorrent introuvable ou non attribuée.');
    }

    if ((int) $rpcAllocation['id'] === (int) $torrentAllocation['id']) {
        throw new RuntimeException('Les ports RPC et BitTorrent utilisent la même allocation.');
    }

    $rpcIp = $rpcAllocation['ip'] ?? '';
    $torrentIp = $torrentAllocation['ip'] ?? '';
    $rpcPort = (int) ($rpcAllocation['port'] ?? 0);

    if (
        $rpcIp === ''
        || !filter_var($rpcIp, FILTER_VALIDATE_IP)
        || !sameIp($rpcIp, $torrentIp)
        || $rpcPort < 1
        || $rpcPort > 65535
    ) {
        throw new RuntimeException('Les allocations RPC et BitTorrent sont invalides.');
    }

    $nodeFqdn = $node['fqdn'] ?? '';
    $nodeSftpPort = (int) ($node['daemon_sftp'] ?? 0);

    if (
        $nodeFqdn === ''
        || preg_match('/[\r\n\/]/', $nodeFqdn)
        || (!validateHostname(strtolower($nodeFqdn)) && !filter_var($nodeFqdn, FILTER_VALIDATE_IP))
        || $nodeSftpPort < 1
        || $nodeSftpPort > 65535
    ) {
        throw new RuntimeException('Informations SFTP du nœud Wings incomplètes.');
    }

    return [
        'server_id' => (int) $attributes['id'],
        'identifier' => $identifier,
        'name' => $name,
        'username' => $username,
        'email' => $email,
        'hostname' => buildHostname($config, $name),
        'rpc_username' => $rpcUsername,
        'rpc_password' => $rpcPassword,
        'rpc_port' => $rpcPort,
        'torrent_port' => $torrentPort,
        'node_fqdn' => $nodeFqdn,
        'node_sftp_port' => $nodeSftpPort,
    ];
}

function buildAdminInstructions(array $config, array $serverData): string
{
    $hostname = $serverData['hostname'];
    $rpcPort = $serverData['rpc_port'];
    $directHost = formatHostForUrl($serverData['node_fqdn']);
    $directUrl = 'http://' . $directHost . ':' . $rpcPort;
    $certificateEmail = $config['certbot']['email'];
    $proxyTarget = $config['apache']['proxy_target'] ?? 'localhost';

    if (!filter_var($certificateEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Adresse e-mail Certbot invalide.');
    }

    /*
     * proxy_target est un nom d'hôte ou une adresse IP, sans schéma ni port.
     */
    if (
        !filter_var($proxyTarget, FILTER_VALIDATE_IP)
        && !preg_match('/^[a-zA-Z0-9.-]+$/', $proxyTarget)
    ) {
        throw new RuntimeException('Cible du reverse proxy Apache invalide.');
    }

    $proxyTarget = formatHostForUrl($proxyTarget);
    $backend = 'http://' . $proxyTarget . ':' . $rpcPort;

    $vhost = <<<APACHE
<VirtualHost *:80>
    ServerName {$hostname}

    ProxyRequests Off
    ProxyPreserveHost On
    ProxyPass / {$backend}/
    ProxyPassReverse / {$backend}/
</VirtualHost>
APACHE;

    $commands = [];
    $commands[] = 'set -e';
    $commands[] = 'cat > /etc/apache2/sites-available/' . $hostname . '.conf <<\'APACHE\'';
    $commands[] = $vhost;
    $commands[] = 'APACHE';
    $commands[] = '';
    $commands[] = 'a2ensite ' . escapeshellarg($hostname . '.conf');
    $commands[] = 'apache2ctl configtest';
    $commands[] = 'systemctl reload apache2';
    $commands[] = '';
    $commands[] = 'certbot --apache --redirect -d ' . escapeshellarg($hostname)
        . ' --email ' . escapeshellarg($certificateEmail)
        . ' --agree-tos --no-eff-email --non-interactive';

    return "TEST DIRECT AVANT CONFIGURATION DU REVERSE PROXY\n\n"
        . "URL directe de Transmission : " . $directUrl . "\n"
        . "Tester cette adresse depuis un navigateur et vérifier la connexion avec les identifiants RPC avant de créer le reverse proxy.\n"
        . "Cette URL utilise HTTP et le nom DNS du nœud Wings ; elle est destinée au contrôle initial par l'administrateur.\n\n"
        . "COMMANDES À EXÉCUTER SUR LE SERVEUR APACHE\n\n"
        . "Ouvrir d'abord un shell root avec : sudo -i\n"
        . "Puis copier et exécuter les commandes ci-dessous dans ce shell.\n\n"
        . implode("\n", $commands)
        . "\n\nAprès exécution, tester :\n"
        . 'https://' . $hostname . "/\n";
}

function markerFile(array $config, int $serverId, string $type = 'complete'): string
{
    if (!in_array($type, ['admin', 'user', 'complete', 'deleted'], true)) {
        throw new RuntimeException('Type de marqueur invalide.');
    }

    return rtrim($config['paths']['data'], '/') . '/mail-' . $type . '-sent-' . $serverId;
}

function writeMarker(string $file, string $content): bool
{
    $directory = dirname($file);
    $temporaryFile = tempnam($directory, '.marker-');

    if ($temporaryFile === false) {
        return false;
    }

    try {
        if (
            file_put_contents($temporaryFile, $content . PHP_EOL, LOCK_EX) === false
            || !chmod($temporaryFile, 0640)
            || !rename($temporaryFile, $file)
        ) {
            return false;
        }

        return true;
    } finally {
        if (is_file($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
}

function readMarker(array $config, int $serverId): ?string
{
    foreach (['complete', 'admin', 'user'] as $type) {
        $file = markerFile($config, $serverId, $type);

        if (!is_file($file)) {
            continue;
        }

        $content = file_get_contents($file);

        if ($content === false) {
            continue;
        }

        $hostname = trim($content);

        if (validateHostname($hostname)) {
            return $hostname;
        }
    }

    return null;
}

function hasInstallationMarker(array $config, int $serverId): bool
{
    return is_file(markerFile($config, $serverId, 'complete'))
        || is_file(markerFile($config, $serverId, 'admin'))
        || is_file(markerFile($config, $serverId, 'user'))
        || is_file(rtrim($config['paths']['data'], '/') . '/mail-sent-' . $serverId);
}

function sendInstallationMails(array $config, array $serverData): bool
{
    $adminEmail = $config['mail']['admin_email'];
    $panelUrl = rtrim($config['pelican']['url'], '/');
    $proxyUrl = $config['domain']['scheme'] . '://' . $serverData['hostname'];

    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Adresse e-mail administrateur invalide.');
    }

    $sftpUsername = $serverData['username'] . '.' . $serverData['identifier'];

    $adminMarker = markerFile($config, $serverData['server_id'], 'admin');
    $userMarker = markerFile($config, $serverData['server_id'], 'user');

    $adminSubject = $config['mail']['subject_prefix']
        . ' Actions requises - serveur Transmission ' . $serverData['hostname'];

    $adminBody = "Un serveur Transmission vient de terminer son installation.\n\n";
    $adminBody .= "SERVEUR\n";
    $adminBody .= "Nom : " . $serverData['name'] . "\n";
    $adminBody .= "Identifiant : " . $serverData['identifier'] . "\n";
    $adminBody .= "Utilisateur Pelican : " . $serverData['username'] . "\n";
    $adminBody .= "E-mail utilisateur : " . $serverData['email'] . "\n";
    $adminBody .= "URL HTTPS prévue (après configuration du reverse proxy) : " . $proxyUrl . "\n\n";
    $adminBody .= buildAdminInstructions($config, $serverData);
    $adminBody .= "\nIMPORTANT\n";
    $adminBody .= "Après exécution des commandes, vérifier le reverse proxy et le fonctionnement de Transmission.\n";
    $adminBody .= "Le second e-mail contient les informations à transmettre à l'utilisateur.\n";
    $adminBody .= "Ne le transférez qu'après avoir effectué ces vérifications.\n";

    $userSubject = $config['mail']['subject_prefix']
        . ' Votre serveur Transmission est prêt - ' . $serverData['hostname'];

    $userBody = "E-mail destiné à : " . $serverData['email'] . "\n";
    $userBody .= "À transférer à l'utilisateur uniquement après validation du serveur par l'administrateur.\n\n";
    $userBody .= "Bonjour,\n\n";
    $userBody .= "Votre serveur Transmission est installé.\n\n";
    $userBody .= "PANEL PELICAN\n";
    $userBody .= "Adresse : " . $panelUrl . "\n";
    $userBody .= "Identifiant : " . $serverData['username'] . "\n\n";
    $userBody .= "TRANSMISSION\n";
    $userBody .= "Adresse Web : " . $proxyUrl . "\n";
    $userBody .= "Identifiant RPC : " . $serverData['rpc_username'] . "\n";
    $userBody .= "Mot de passe RPC : " . $serverData['rpc_password'] . "\n";
    $userBody .= "Port BitTorrent TCP/UDP : " . $serverData['torrent_port'] . "\n\n";
    $userBody .= "ACCÈS SFTP WINGS\n";
    $userBody .= "Hôte : " . $serverData['node_fqdn'] . "\n";
    $userBody .= "Port : " . $serverData['node_sftp_port'] . "\n";
    $userBody .= "Identifiant : " . $sftpUsername . "\n";
    $userBody .= "Mot de passe : mot de passe de votre compte Pelican.\n\n";
    $userBody .= "À propos des mots de passe : celui de Transmission est généralement identique à celui de votre compte Pelican, qui est également utilisé pour l'accès SFTP.\n\n";
    $userBody .= "CONFIGURATION ON-COMPLETE\n";
    $userBody .= "Consultez la documentation pour configurer le script on-complete.sh et automatiser le traitement des téléchargements.\n";
    $userBody .= rtrim($config['documentation']['usage_url'], '/') . "\n\n";
    $userBody .= "Bonne utilisation !\n";

    if (!is_file($adminMarker)) {
        if (!sendMail($config, $adminEmail, $adminSubject, $adminBody, 'administrateur')) {
            return false;
        }

        if (!writeMarker($adminMarker, $serverData['hostname'])) {
            logMessage($config, 'E-mail administrateur envoyé, mais impossible d’enregistrer son marqueur pour le serveur ' . $serverData['server_id'] . '.');
            return false;
        }
    }

    if (!is_file($userMarker)) {
        if (!sendMail($config, $adminEmail, $userSubject, $userBody, 'informations utilisateur')) {
            return false;
        }

        if (!writeMarker($userMarker, $serverData['hostname'])) {
            logMessage($config, 'E-mail utilisateur envoyé, mais impossible d’enregistrer son marqueur pour le serveur ' . $serverData['server_id'] . '.');
            return false;
        }
    }

    if (!writeMarker(markerFile($config, $serverData['server_id']), $serverData['hostname'])) {
        logMessage($config, 'Deux e-mails envoyés, mais impossible d’enregistrer le marqueur complet pour le serveur ' . $serverData['server_id'] . '.');
        return false;
    }

    return true;
}

function processUpdatedServer(array $config, array $payload): void
{
    $data = $payload['data'] ?? [];
    $serverId = (int) ($data['id'] ?? 0);

    if ($serverId < 1) {
        throw new RuntimeException('Identifiant serveur absent du webhook.');
    }

    debugLog($config, 'Événement updated: Server reçu', [
        'server_id' => $serverId,
        'egg_id' => $data['egg_id'] ?? null,
        'status' => $data['status'] ?? null,
        'installed_at' => $data['installed_at'] ?? null,
        'data' => $data,
    ]);

    if (
        isset($data['egg_id'])
        && (int) $data['egg_id'] !== (int) $config['pelican']['egg_id']
    ) {
        logMessage($config, 'Serveur ' . $serverId . ' ignoré : Egg différent (egg_id=' . $data['egg_id'] . ').');
        return;
    }

    debugLog($config, 'Récupération des attributs actuels du serveur ' . $serverId . ' via l’API Pelican.');
    $server = apiGet($config, 'servers/' . $serverId . '?include=user,node,allocations,variables');
    $attributes = $server['attributes'] ?? [];

    $eggId = $data['egg_id'] ?? $attributes['egg'] ?? null;
    $status = $data['status'] ?? $attributes['status'] ?? null;
    $installedAt = $data['installed_at'] ?? $attributes['installed_at'] ?? null;

    debugLog($config, 'État du serveur confirmé par les données Pelican', [
        'server_id' => $serverId,
        'egg_id' => $eggId,
        'status' => $status,
        'installed_at' => $installedAt,
    ]);

    if ((int) $eggId !== (int) $config['pelican']['egg_id']) {
        logMessage($config, 'Serveur ' . $serverId . ' ignoré : Egg différent ou absent (egg_id=' . ($eggId ?? 'absent') . ').');
        return;
    }

    if (in_array($status, ['install_failed', 'reinstall_failed'], true)) {
        logMessage($config, 'ÉCHEC INSTALLATION signalé par Pelican pour le serveur ' . $serverId . ' (status=' . $status . ').');
        debugLog($config, 'Pelican signale explicitement un échec d’installation ou de réinstallation', [
            'event_data' => $data,
            'server_attributes' => $attributes,
        ]);
        return;
    }

    if (empty($installedAt)) {
        logMessage($config, 'Serveur ' . $serverId . ' ignoré : installation non terminée (status=' . ($status ?? 'null') . ', installed_at absent).');
        debugLog($config, 'Installation non confirmée par Pelican ; aucune notification ne sera envoyée', [
            'event_data' => $data,
            'server_attributes' => $attributes,
        ]);
        return;
    }

    $marker = markerFile($config, $serverId);

    if (
        is_file($marker)
        || (
            is_file(markerFile($config, $serverId, 'admin'))
            && is_file(markerFile($config, $serverId, 'user'))
        )
        || is_file(rtrim($config['paths']['data'], '/') . '/mail-sent-' . $serverId)
    ) {
        logMessage($config, 'Serveur ' . $serverId . ' déjà notifié : aucun nouvel e-mail.');
        return;
    }

    debugLog($config, 'Installation confirmée ; validation des informations et allocations Transmission pour le serveur ' . $serverId);
    $serverData = buildServerData($config, $server);
    debugLog($config, 'Données Transmission validées', [
        'server_id' => $serverData['server_id'],
        'hostname' => $serverData['hostname'],
        'rpc_port' => $serverData['rpc_port'],
        'torrent_port' => $serverData['torrent_port'],
        'node_fqdn' => $serverData['node_fqdn'],
        'username' => $serverData['username'],
        'email' => $serverData['email'],
    ]);

    if (!sendInstallationMails($config, $serverData)) {
        throw new RuntimeException('Échec de l’envoi des e-mails de notification.');
    }

    debugLog($config, 'Traitement installation terminé et notifications traitées pour le serveur ' . $serverId);
    logMessage(
        $config,
        'Deux e-mails envoyés à ' . $config['mail']['admin_email']
        . ' pour le serveur ' . $serverId . ' (' . $serverData['hostname'] . ').'
    );
}

function processDeletedServer(array $config, array $payload): void
{
    $data = $payload['data'] ?? [];
    $serverId = (int) ($data['id'] ?? 0);

    if ($serverId < 1) {
        throw new RuntimeException('Identifiant serveur absent du webhook de suppression.');
    }

    $deleteMarker = markerFile($config, $serverId, 'deleted');

    if (is_file($deleteMarker)) {
        logMessage($config, 'Suppression du serveur ' . $serverId . ' déjà notifiée.');
        return;
    }

    $eggId = $data['egg_id'] ?? null;

    if (
        $eggId !== null
        && (int) $eggId !== (int) $config['pelican']['egg_id']
    ) {
        logMessage($config, 'Suppression du serveur ' . $serverId . ' ignorée : Egg différent.');
        return;
    }

    if (!hasInstallationMarker($config, $serverId)) {
        logMessage($config, 'Suppression du serveur ' . $serverId . ' ignorée : aucune installation gérée identifiée.');
        return;
    }

    /*
     * Le nom DNS est récupéré depuis le marqueur créé lors de l'installation.
     * Le serveur ayant déjà été supprimé de Pelican, son nom ne peut plus
     * être récupéré par l'API.
     */
    $hostname = readMarker($config, $serverId);
    $username = $data['username'] ?? '';
    $identifier = $data['identifier'] ?? '';

    /*
     * Compatibilité avec les anciennes installations :
     * si aucun marqueur ne contient le nom DNS, reconstruire l'ancien format.
     */
    if ($hostname === null) {
        $ownerId = (int) ($data['owner_id'] ?? 0);

        if (
            $ownerId < 1
            || $identifier === ''
            || !preg_match('/^[a-zA-Z0-9-]+$/', $identifier)
        ) {
            throw new RuntimeException('Impossible de retrouver le nom DNS du serveur supprimé.');
        }

        $user = apiGet($config, 'users/' . $ownerId);
        $username = $user['attributes']['username'] ?? '';

        if ($username === '') {
            throw new RuntimeException('Impossible de retrouver le nom de l’utilisateur du serveur supprimé.');
        }

        $hostname = buildLegacyHostname($config, $username, $identifier);
    }

    if (!validateHostname($hostname)) {
        throw new RuntimeException('Nom DNS invalide dans le marqueur de suppression.');
    }

    $subject = $config['mail']['subject_prefix']
        . ' Suppression manuelle requise - ' . $hostname;

    $body = "Un serveur Transmission a été supprimé de Pelican.\n\n";
    $body .= "Nom DNS : " . $hostname . "\n";

    if ($username !== '') {
        $body .= "Utilisateur : " . $username . "\n";
    }

    if ($identifier !== '') {
        $body .= "Identifiant : " . $identifier . "\n";
    }

    $httpConfig = $hostname . '.conf';
    $httpsConfig = $hostname . '-le-ssl.conf';

    $body .= "\nSi le reverse proxy avait été créé, ouvrir un shell root avec sudo -i, puis exécuter :\n\n";
    $body .= "# Désactiver les deux VirtualHosts Apache (HTTP et HTTPS)\n";
    $body .= "a2dissite " . escapeshellarg($httpConfig) . " " . escapeshellarg($httpsConfig) . " || true\n\n";
    $body .= "# Supprimer les deux fichiers de configuration\n";
    $body .= "rm -f "
        . escapeshellarg('/etc/apache2/sites-available/' . $httpConfig) . " "
        . escapeshellarg('/etc/apache2/sites-available/' . $httpsConfig) . "\n\n";
    $body .= "# Vérifier la configuration et recharger Apache\n";
    $body .= "apache2ctl configtest && systemctl reload apache2\n\n";
    $body .= "Pour supprimer également le certificat Let's Encrypt associé, exécuter :\n";
    $body .= "certbot delete --cert-name " . escapeshellarg($hostname) . "\n";

    if (!sendMail(
        $config,
        $config['mail']['admin_email'],
        $subject,
        $body,
        'suppression'
    )) {
        throw new RuntimeException('Impossible d’envoyer la notification de suppression à l’administrateur.');
    }

    if (!writeMarker($deleteMarker, $hostname)) {
        throw new RuntimeException('Notification de suppression envoyée, mais impossible d’enregistrer son marqueur.');
    }

    foreach ([
        markerFile($config, $serverId),
        markerFile($config, $serverId, 'admin'),
        markerFile($config, $serverId, 'user'),
        rtrim($config['paths']['data'], '/') . '/mail-sent-' . $serverId,
    ] as $marker) {
        if (is_file($marker) && !unlink($marker)) {
            logMessage($config, 'Impossible de supprimer le marqueur ' . $marker);
        }
    }

    logMessage($config, 'Notification de suppression envoyée pour ' . $hostname);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, 'Méthode non autorisée.');
}

$secretHeader = $config['webhook']['secret_header'];
$receivedSecret = requestHeader($secretHeader);

if (
    empty($config['webhook']['secret'])
    || $receivedSecret === null
    || !hash_equals($config['webhook']['secret'], $receivedSecret)
) {
    respond(403, 'Authentification webhook invalide.');
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

if ($contentLength > (int) $config['webhook']['max_body_size']) {
    respond(413, 'Requête trop volumineuse.');
}

$rawBody = file_get_contents('php://input');

if ($rawBody === false || strlen($rawBody) > (int) $config['webhook']['max_body_size']) {
    respond(413, 'Requête trop volumineuse.');
}

$payload = json_decode($rawBody, true);

if (!is_array($payload)) {
    respond(400, 'JSON invalide.');
}

$event = requestHeader($config['webhook']['event_header']) ?? ($payload['event'] ?? '');

global $requestLogContext;
$requestLogContext['event'] = $event !== '' ? $event : 'non communiqué';

if ($event === 'created: Server') {
    respond(200, 'Événement ignoré.');
}

if (!in_array($event, ['updated: Server', 'deleted: Server'], true)) {
    respond(200, 'Événement non traité.');
}

$debugStartedAt = microtime(true);
$debugRequestId = bin2hex(random_bytes(6));
logMessage($config, requestLogContext() . ' Requête acceptée après authentification et filtrage ; request_id=' . $debugRequestId);
debugLog($config, 'Début du traitement ; request_id=' . $debugRequestId . ', taille_body=' . strlen($rawBody) . ' octets', $payload);

$dataDir = $config['paths']['data'];

if (!is_dir($dataDir) && !mkdir($dataDir, 0750, true) && !is_dir($dataDir)) {
    respond(500, 'Impossible de créer le répertoire de travail.');
}

$lockFile = $config['processing']['lock_file'];
$lock = fopen($lockFile, 'c');

if ($lock === false || !flock($lock, LOCK_EX)) {
    respond(503, 'Impossible de verrouiller le traitement.');
}

try {
    if ($event === 'updated: Server') {
        processUpdatedServer($config, $payload);
    } else {
        processDeletedServer($config, $payload);
    }

    debugLog($config, 'Fin du traitement ; request_id=' . $debugRequestId . ', durée=' . round(microtime(true) - $debugStartedAt, 3) . ' s');
    flock($lock, LOCK_UN);
    fclose($lock);

    respond(200, 'Événement traité.');
} catch (Throwable $exception) {
    logMessage($config, 'ERREUR webhook ; request_id=' . $debugRequestId . ' : ' . $exception->getMessage());
    debugLog($config, 'Exception pendant le traitement ; request_id=' . $debugRequestId . ', classe=' . get_class($exception) . ', durée=' . round(microtime(true) - $debugStartedAt, 3) . ' s');

    flock($lock, LOCK_UN);
    fclose($lock);

    respond(500, 'Erreur lors du traitement du webhook.');
}
