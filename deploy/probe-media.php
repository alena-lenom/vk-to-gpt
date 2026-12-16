<?php
declare(strict_types=1);

// One-shot, fixed-target read-only VK capability diagnostic. Emit metadata only.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
if (PHP_SAPI !== 'cli') {
    exit(1);
}

function probeMedia(string $method, array $params, string $token, int $owner): array
{
    if (!in_array($method, ['photos.getAlbums', 'photos.get', 'stories.get', 'video.get'], true)) {
        throw new RuntimeException('Unexpected method');
    }
    $body = '';
    $curl = curl_init('https://api.vk.com/method/'.$method);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params + ['access_token' => $token, 'v' => '5.199']),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 2097152) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    try {
        $ok = curl_exec($curl);
        $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    } finally {
        curl_close($curl);
    }
    if ($ok === false || $http !== 200) return ['transport_error', $http, 0, 'unknown'];
    $payload = json_decode($body, true, 64);
    if (!is_array($payload)) return ['invalid_response', $http, 0, 'unknown'];
    if (isset($payload['error'])) {
        $code = $payload['error']['error_code'] ?? null;
        return ['vk_error', $http, is_int($code) ? $code : 0, 'unknown'];
    }
    $items = $payload['response']['items'] ?? null;
    if (!is_array($items)) return ['unexpected_shape', $http, 0, 'unknown'];
    if ($method === 'video.get') {
        $counts = ['matched' => 0, 'foreign' => 0, 'missing_owner' => 0, 'invalid_id' => 0, 'duplicate' => 0, 'invalid_row' => 0];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) { ++$counts['invalid_row']; continue; }
            if (!is_int($item['owner_id'] ?? null)) { ++$counts['missing_owner']; continue; }
            if ($item['owner_id'] !== $owner) { ++$counts['foreign']; continue; }
            if (!is_int($item['id'] ?? null) || $item['id'] <= 0) { ++$counts['invalid_id']; continue; }
            if (isset($seen[$item['id']])) { ++$counts['duplicate']; continue; }
            $seen[$item['id']] = true;
            ++$counts['matched'];
        }
        echo 'VIDEO_CLASSIFICATION='.json_encode($counts, JSON_THROW_ON_ERROR)."\n";
    }
    $matched = 0;
    $foreign = 0;
    $check = static function (array $item) use ($owner, &$matched, &$foreign): void {
        if (is_int($item['owner_id'] ?? null)) {
            if ($item['owner_id'] === $owner) ++$matched;
            else ++$foreign;
        }
    };
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $check($item);
        if ($method === 'stories.get' && is_array($item['stories'] ?? null)) {
            foreach ($item['stories'] as $story) if (is_array($story)) $check($story);
        }
    }
    return ['ok', $http, 0, $foreign ? 'foreign' : ($matched ? 'matched' : ($items === [] ? 'empty' : 'unverified'))];
}

// Read the same persisted access token used by the installed VK ID entrypoint.
// Never call the refresh path or read a refresh token; the database stays read-only.
function storedUserAccess(array $config): array
{
    $configured = $config['VK_USER_TOKEN'] ?? null;
    if (is_string($configured) && $configured !== '') return [$configured, 'config'];
    $db = $config['MCP_OAUTH_DB'] ?? null;
    if (!is_string($db) || $db === '' || !is_file($db)) return [null, 'store_missing'];
    try {
        $pdo = new PDO('sqlite:'.$db, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('PRAGMA query_only = ON');
        $row = $pdo->query('SELECT access_token, expires_at FROM vkid_tokens WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['access_token'] ?? null) || $row['access_token'] === '') {
            return [null, 'store_empty'];
        }
        if (time() >= (int)$row['expires_at'] - 120) return [null, 'store_expired_or_near_expiry'];
        return [$row['access_token'], 'store_fresh'];
    } catch (Throwable) {
        return [null, 'store_unavailable'];
    }
}

try {
    $config = require '/var/www/u3641285/data/vk-to-gpt/shared/config.php';
    if (!is_array($config)) throw new RuntimeException('Invalid config');
    $personal = $config['VK_PERSONAL_OWNER_ID'] ?? null;
    $group = $config['VK_COMMUNITY_ID'] ?? null;
    foreach ([$personal, $group] as $id) {
        if (!is_string($id) || !ctype_digit($id) || (int)$id <= 0 || (int)$id > 2147483647) {
            throw new RuntimeException('Invalid configured owner');
        }
    }
    $keys = [
        'service' => 'VK_ID_SERVICE_TOKEN',
        'user' => 'VK_USER_TOKEN',
        'group' => 'VK_COMMUNITY_TOKEN',
    ];
    [$userToken, $userSource] = storedUserAccess($config);
    printf("user_credential_source=%s\n", $userSource);
    foreach (['personal' => (int)$personal, 'community' => -(int)$group] as $target => $owner) {
        // Independent, predeclared method/credential tests, not fallback after denial.
        $cases = [
            ['stories.get', [], $target === 'community' ? ['group', 'user'] : ['user']],
            ['video.get', ['count' => $target === 'personal' ? 100 : 1, 'offset' => 0], ['user']],
        ];
        foreach ($cases as [$method, $args, $types]) {
            foreach ($types as $type) {
                $token = $type === 'user' ? $userToken : ($config[$keys[$type]] ?? null);
                if (!is_string($token) || $token === '') {
                    printf("%s %s %s missing_credential\n", $target, $method, $type);
                    continue;
                }
                [$status, $http, $code, $binding] = probeMedia($method, ['owner_id' => $owner] + $args, $token, $owner);
                printf("%s %s %s %s http=%d vk_code=%d owner=%s\n", $target, $method, $type, $status, $http, $code, $binding);
                usleep(400000);
            }
        }
    }
} catch (Throwable) {
    fwrite(STDERR, "Media capability probe failed; sensitive details withheld\n");
    exit(1);
}
