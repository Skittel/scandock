<?php

namespace App\Libraries;

use App\Models\TenantModel;

/**
 * Uploads scans to a SharePoint document library (Teams channel files are
 * SharePoint folders too) with an app-only Microsoft Graph token.
 *
 * Recommended permission: application permission Sites.Selected with admin
 * consent, plus a "write" grant for each site (POST /sites/{id}/permissions).
 * Broader permissions (Sites.ReadWrite.All etc.) work as well.
 *
 * Target folders are entered as the address of the folder in SharePoint and
 * resolved to drive and item IDs, so renaming or moving the folder later does
 * not break the upload.
 *
 * The demo tenant has no Microsoft connection: all calls are simulated.
 */
class SharePointClient
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    /** Application permissions that allow writing to a site. */
    public const WRITE_ROLES = ['Sites.Selected', 'Sites.ReadWrite.All', 'Sites.Manage.All', 'Sites.FullControl.All'];

    /** Upload chunk size: a multiple of 320 KiB as required by Graph. */
    private const CHUNK = 320 * 1024 * 32;

    /**
     * Checks that the app has an application permission for SharePoint.
     *
     * @return array{ok: bool, message: ?string, roles: list<string>}
     */
    public function checkPermission(array $tenant): array
    {
        if ($this->isDemo($tenant)) {
            return ['ok' => true, 'message' => null, 'roles' => ['Sites.Selected']];
        }
        $token = $this->token($tenant, true);
        if (is_array($token)) {
            return ['ok' => false, 'message' => $token['error'], 'roles' => []];
        }
        $roles = self::roles($token);
        if (array_intersect($roles, self::WRITE_ROLES) === []) {
            return ['ok' => false, 'message' => 'Der ScanDock-App fehlt die Anwendungsberechtigung „Sites.Selected“ (Microsoft Graph) mit Administratorzustimmung.', 'roles' => $roles];
        }

        return ['ok' => true, 'message' => null, 'roles' => $roles];
    }

    /**
     * Resolves the address of a SharePoint folder to site, drive and folder IDs.
     *
     * Result on success: ok, site_id, drive_id, item_id, label.
     * On failure: ok=false, reason (bad_url|not_granted|not_found|not_folder|error),
     * message, and host/site_path when they could be read from the address.
     */
    public function resolveFolder(array $tenant, string $url): array
    {
        $parsed = self::parseUrl($url);
        if ($parsed === null) {
            return ['ok' => false, 'reason' => 'bad_url', 'message' => 'Die Adresse ist kein SharePoint-Ordner. Bitte den Ordner in SharePoint öffnen (in Teams: Kanal → Dateien → „In SharePoint öffnen“) und die Adresse aus der Adressleiste des Browsers kopieren.'];
        }
        $base = ['host' => $parsed['host'], 'site_path' => $parsed['site_path']];

        if ($this->isDemo($tenant)) {
            // Sites whose name contains "nicht-freigegeben" show the grant instructions (screenshots).
            if (stripos($parsed['site_path'], 'nicht-freigegeben') !== false) {
                return ['ok' => false, 'reason' => 'not_granted', 'message' => 'Die Site wurde nicht gefunden oder ist für ScanDock nicht freigegeben.'] + $base;
            }
            $folder   = trim(substr($parsed['folder_path'], strlen($parsed['site_path'])), '/');
            $segments = explode('/', $folder);
            if (in_array($segments[0], ['Shared Documents', 'Freigegebene Dokumente'], true)) {
                $segments[0] = 'Dokumente';
            }

            return ['ok' => true, 'site_id' => 'demo-site', 'drive_id' => 'demo-drive', 'item_id' => 'demo-' . substr(sha1($folder), 0, 12),
                'label' => implode(' › ', array_filter([basename($parsed['site_path']) ?: 'Muster GmbH', ...$segments]))] + $base;
        }

        $token = $this->token($tenant);
        if (is_array($token)) {
            return ['ok' => false, 'reason' => 'error', 'message' => $token['error']] + $base;
        }

        // Site: GET /sites/{host}:/{path} (root site: /sites/{host})
        $sitePath = $parsed['site_path'] === '' ? '/sites/' . $parsed['host'] : '/sites/' . $parsed['host'] . ':' . self::encodePath($parsed['site_path']);
        $site     = $this->graph('GET', $sitePath . '?$select=id,displayName,webUrl', $token);
        if ($site['status'] === 403 || $site['status'] === 404 || $site['status'] === 401) {
            return ['ok' => false, 'reason' => 'not_granted', 'message' => 'Die Site wurde nicht gefunden oder ist für ScanDock nicht freigegeben.'] + $base;
        }
        if ($site['status'] !== 200) {
            return ['ok' => false, 'reason' => 'error', 'message' => self::graphError($site)] + $base;
        }
        $base['site_id']   = $site['body']['id'];
        $base['site_name'] = (string) ($site['body']['displayName'] ?? basename($parsed['site_path']));

        // Library: the drive whose address is the longest prefix of the folder path.
        $drives = $this->graph('GET', '/sites/' . rawurlencode($base['site_id']) . '/drives?$select=id,name,webUrl', $token);
        if ($drives['status'] !== 200) {
            return ['ok' => false, 'reason' => in_array($drives['status'], [401, 403], true) ? 'not_granted' : 'error', 'message' => self::graphError($drives)] + $base;
        }
        // Compare paths relative to the site: after a change of the site address
        // Graph still finds the site by its old path, but reports the libraries
        // under the new one.
        $sitePath   = rtrim(rawurldecode((string) parse_url((string) ($site['body']['webUrl'] ?? ''), PHP_URL_PATH)), '/');
        $folderPath = '/' . trim(substr(rawurldecode($parsed['folder_path']), strlen($parsed['site_path'])), '/');
        $drive      = null;
        $rest       = '';
        foreach ($drives['body']['value'] ?? [] as $candidate) {
            $drivePath = rtrim(rawurldecode((string) parse_url((string) ($candidate['webUrl'] ?? ''), PHP_URL_PATH)), '/');
            if ($sitePath !== '' && stripos($drivePath, $sitePath . '/') === 0) {
                $drivePath = substr($drivePath, strlen($sitePath));
            }
            if ($drivePath !== '' && (strcasecmp($folderPath, $drivePath) === 0 || stripos($folderPath . '/', $drivePath . '/') === 0)
                && ($drive === null || strlen($drivePath) > strlen($drive['path']))) {
                $drive = ['id' => $candidate['id'], 'name' => (string) ($candidate['name'] ?? ''), 'path' => $drivePath];
                $rest  = trim(substr($folderPath, strlen($drivePath)), '/');
            }
        }
        if ($drive === null) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => 'In der Site wurde keine Dokumentbibliothek zu dieser Adresse gefunden.'] + $base;
        }

        $itemPath = $rest === '' ? '/root' : '/root:' . self::encodePath('/' . $rest) . ':';
        $item     = $this->graph('GET', '/drives/' . rawurlencode($drive['id']) . $itemPath . '?$select=id,name,folder,webUrl', $token);
        if ($item['status'] === 404) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => 'Der Ordner „' . $rest . '“ wurde in der Bibliothek „' . $drive['name'] . '“ nicht gefunden.'] + $base;
        }
        if ($item['status'] !== 200) {
            return ['ok' => false, 'reason' => in_array($item['status'], [401, 403], true) ? 'not_granted' : 'error', 'message' => self::graphError($item)] + $base;
        }
        if (! isset($item['body']['folder'])) {
            return ['ok' => false, 'reason' => 'not_folder', 'message' => 'Die Adresse zeigt auf eine Datei, nicht auf einen Ordner.'] + $base;
        }

        return $base + [
            'ok'       => true,
            'drive_id' => $drive['id'],
            'item_id'  => $item['body']['id'],
            'label'    => implode(' › ', array_filter([$base['site_name'], $drive['name'], str_replace('/', ' › ', $rest)], static fn ($p) => $p !== '')),
        ];
    }

    /**
     * Checks write access by creating and deleting a small file in the folder.
     *
     * @return string|null error message, null if writing works
     */
    public function testWrite(array $tenant, string $driveId, string $itemId): ?string
    {
        if ($this->isDemo($tenant)) {
            return null;
        }
        $token = $this->token($tenant);
        if (is_array($token)) {
            return $token['error'];
        }
        $name   = '.scandock-test-' . bin2hex(random_bytes(4)) . '.txt';
        $create = $this->graph('PUT', '/drives/' . rawurlencode($driveId) . '/items/' . rawurlencode($itemId) . ':/' . rawurlencode($name) . ':/content', $token,
            'ScanDock write test, this file is deleted immediately.', 'text/plain');
        if (! in_array($create['status'], [200, 201], true)) {
            return in_array($create['status'], [401, 403], true)
                ? 'ScanDock darf in diesen Ordner nicht schreiben. Die Freigabe der Site braucht die Rolle „write“.'
                : self::graphError($create);
        }
        $this->graph('DELETE', '/drives/' . rawurlencode($driveId) . '/items/' . rawurlencode($create['body']['id']), $token);

        return null;
    }

    /**
     * Uploads a file into the folder. An existing file is never overwritten:
     * a four-digit counter is appended to the name instead (name_0001.pdf).
     *
     * @return array{ok: bool, name?: string, web_url?: string, message?: string, retry_after?: int, permanent?: bool}
     */
    public function upload(array $tenant, string $driveId, string $itemId, string $file, string $name): array
    {
        if ($this->isDemo($tenant)) {
            return ['ok' => true, 'name' => $name, 'web_url' => 'https://muster.sharepoint.com/sites/Demo/Shared%20Documents/Scans/' . rawurlencode($name)];
        }
        $token = $this->token($tenant);
        if (is_array($token)) {
            return ['ok' => false, 'message' => $token['error']];
        }
        $folder = '/drives/' . rawurlencode($driveId) . '/items/' . rawurlencode($itemId);

        // Find a free name.
        $parts  = ScanFileName::split($name);
        $target = null;
        for ($i = 0; $i <= 9999 && $target === null; $i++) {
            $candidate = $i === 0 ? $name : sprintf('%s_%04d%s', $parts['base'], $i, $parts['ext'] === '' ? '' : '.' . $parts['ext']);
            $exists    = $this->graph('GET', $folder . ':/' . rawurlencode($candidate) . '?$select=id', $token);
            if ($exists['status'] === 404) {
                $target = $candidate;
            } elseif ($exists['status'] !== 200) {
                return $this->failure($exists);
            }
        }
        if ($target === null) {
            return ['ok' => false, 'message' => 'Kein freier Dateiname im Zielordner gefunden.'];
        }

        $session = $this->graph('POST', $folder . ':/' . rawurlencode($target) . ':/createUploadSession', $token,
            json_encode(['item' => ['@microsoft.graph.conflictBehavior' => 'fail']]), 'application/json');
        if ($session['status'] !== 200 || empty($session['body']['uploadUrl'])) {
            return $this->failure($session);
        }

        $size   = filesize($file);
        $handle = fopen($file, 'rb');
        try {
            for ($offset = 0; $offset < $size || $size === 0; $offset += self::CHUNK) {
                $chunk = $size === 0 ? '' : fread($handle, self::CHUNK);
                $end   = $offset + strlen($chunk) - 1;
                // The upload URL is pre-authenticated: no Authorization header.
                $result = $this->request('PUT', $session['body']['uploadUrl'], null, $chunk, 'application/octet-stream', [
                    'Content-Range: bytes ' . $offset . '-' . max($end, 0) . '/' . $size,
                ]);
                if (in_array($result['status'], [200, 201], true)) {
                    return ['ok' => true, 'name' => (string) ($result['body']['name'] ?? $target), 'web_url' => (string) ($result['body']['webUrl'] ?? '')];
                }
                if ($result['status'] !== 202) {
                    $this->request('DELETE', $session['body']['uploadUrl'], null);

                    return $this->failure($result);
                }
                if ($size === 0) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        return ['ok' => false, 'message' => 'Der Upload wurde von Microsoft nicht abgeschlossen.'];
    }

    /**
     * The Graph Explorer requests that grant the app write access to one site.
     *
     * @return array{get: string, post: string, body: string}
     */
    public static function grantCommands(array $tenant, string $host, string $sitePath, ?string $siteId = null): array
    {
        return [
            'get'  => self::GRAPH . '/sites/' . ($sitePath === '' ? $host : $host . ':' . $sitePath),
            'post' => self::GRAPH . '/sites/' . ($siteId ?? '<id aus Schritt 1>') . '/permissions',
            'body' => json_encode([
                'roles'               => ['write'],
                'grantedToIdentities' => [['application' => ['id' => (string) $tenant['entra_client_id'], 'displayName' => 'ScanDock']]],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * Splits a SharePoint address into host, site path and folder path.
     * Understands library views (…/Forms/AllItems.aspx?id=/sites/x/lib/folder)
     * and direct folder addresses (…/sites/x/lib/folder). Sharing links
     * (/:f:/…) and Teams links cannot be resolved without broader rights.
     *
     * @return array{host: string, site_path: string, folder_path: string}|null
     */
    public static function parseUrl(string $url): ?array
    {
        $url   = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! preg_match('/^[a-z0-9-]+(-my)?\.sharepoint\.com$/i', $parts['host'] ?? '')) {
            return null;
        }
        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '/';
        if (preg_match('#^/:[a-z]:/#i', $path) === 1) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        foreach (['id', 'RootFolder'] as $param) {
            if (! empty($query[$param]) && is_string($query[$param]) && str_starts_with($query[$param], '/')) {
                $path = $query[$param];
                break;
            }
        }
        $path = rawurldecode($path);
        // Strip a library view page (/Forms/AllItems.aspx) or any other .aspx page.
        $path = preg_replace('#/Forms/[^/]+\.aspx$#i', '', $path);
        $path = preg_replace('#/[^/]+\.aspx$#i', '', $path);
        if (preg_match('#^/(sites|teams)/([^/]+)#i', $path, $m) === 1) {
            $sitePath = '/' . strtolower($m[1]) . '/' . $m[2];
        } else {
            $sitePath = '';
        }
        if (trim(substr($path, strlen($sitePath)), '/') === '') {
            return null; // the site itself, no library or folder
        }

        return ['host' => $host, 'site_path' => $sitePath, 'folder_path' => rtrim($path, '/')];
    }

    private function isDemo(array $tenant): bool
    {
        return ($tenant['slug'] ?? '') === config('ScanDock')->demoSlug;
    }

    /**
     * App-only token, or ['error' => message].
     */
    private function token(array $tenant, bool $fresh = false): string|array
    {
        $key = 'sharepoint_' . (int) $tenant['id'] . '_apptoken';
        if (! $fresh && is_string($cached = cache($key))) {
            return $cached;
        }
        $secret = model(TenantModel::class)->clientSecret($tenant);
        if ($secret === null || empty($tenant['entra_tenant_id'])) {
            return ['error' => 'Für diesen Kunden ist keine Entra-App eingerichtet.'];
        }
        $result = $this->request('POST', 'https://login.microsoftonline.com/' . rawurlencode($tenant['entra_tenant_id']) . '/oauth2/v2.0/token', null,
            http_build_query([
                'client_id'     => $tenant['entra_client_id'],
                'client_secret' => $secret,
                'grant_type'    => 'client_credentials',
                'scope'         => 'https://graph.microsoft.com/.default',
            ]), 'application/x-www-form-urlencoded');
        if ($result['status'] !== 200 || empty($result['body']['access_token'])) {
            return ['error' => 'Microsoft meldet: ' . EntraOidc::describeError((string) ($result['body']['error_description'] ?? $result['body']['error'] ?? 'HTTP ' . $result['status']))];
        }
        cache()->save($key, $result['body']['access_token'], max(60, (int) ($result['body']['expires_in'] ?? 3600) - 300));

        return $result['body']['access_token'];
    }

    /**
     * Application permissions (roles claim) of an app-only token.
     *
     * @return list<string>
     */
    private static function roles(string $token): array
    {
        $payload = explode('.', $token)[1] ?? '';
        $claims  = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        return array_values(array_map('strval', (array) ($claims['roles'] ?? [])));
    }

    private function graph(string $method, string $path, string $token, ?string $body = null, ?string $type = null): array
    {
        return $this->request($method, self::GRAPH . $path, $token, $body, $type);
    }

    /**
     * @return array{status: int, body: array, retry_after: ?int, raw: string}
     */
    private function request(string $method, string $url, ?string $token, ?string $body = null, ?string $type = null, array $headers = []): array
    {
        $curl = curl_init($url);
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        if ($type !== null) {
            $headers[] = 'Content-Type: ' . $type;
        }
        $retryAfter = null;
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = (int) trim(substr($line, 12));
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $raw    = curl_exec($curl);
        $status = $raw === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error  = $raw === false ? curl_error($curl) : '';
        curl_close($curl);

        return [
            'status'      => $status,
            'body'        => is_string($raw) ? (json_decode($raw, true) ?: []) : ['error' => ['message' => $error]],
            'retry_after' => $retryAfter,
            'raw'         => is_string($raw) ? $raw : '',
        ];
    }

    private function failure(array $result): array
    {
        $failure = ['ok' => false, 'message' => self::graphError($result)];
        if (in_array($result['status'], [429, 503], true)) {
            $failure['retry_after'] = max(30, (int) ($result['retry_after'] ?? 60));
        }
        if (in_array($result['status'], [401, 403], true)) {
            $failure['message'] = 'ScanDock darf nicht in den Zielordner schreiben (Freigabe der Site oder Berechtigung fehlt).';
        }
        if ($result['status'] === 404) {
            $failure['message'] = 'Der Zielordner existiert nicht mehr.';
        }

        return $failure;
    }

    private static function graphError(array $result): string
    {
        $message = (string) ($result['body']['error']['message'] ?? '');

        return match (true) {
            $result['status'] === 0   => 'Microsoft ist nicht erreichbar' . ($message !== '' ? ' (' . $message . ')' : '') . '.',
            $result['status'] === 429 => 'Microsoft drosselt die Anfragen gerade, es wird später erneut versucht.',
            default                   => 'Microsoft meldet HTTP ' . $result['status'] . ($message !== '' ? ': ' . mb_substr($message, 0, 200) : '') . '.',
        };
    }

    /**
     * Encodes each segment of a path for use in a Graph URL.
     */
    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
