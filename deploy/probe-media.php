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
    return ['ok', $http, 0, $foreign ? 'foreign' : ($matched ? 'matched' : 'unverified')];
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
    foreach (['personal' => (int)$personal, 'community' => -(int)$group] as $target => $owner) {
        // Independent, predeclared method/credential tests, not fallback after denial.
        $cases = [
            ['photos.getAlbums', ['count' => 1, 'offset' => 0], ['service', 'user']],
            ['photos.get', ['album_id' => 'wall', 'count' => 1, 'offset' => 0], ['service', 'user']],
            ['stories.get', [], $target === 'community' ? ['group', 'user'] : ['user']],
            ['video.get', ['count' => 1, 'offset' => 0], ['user']],
        ];
        foreach ($cases as [$method, $args, $types]) {
            foreach ($types as $type) {
                $token = $config[$keys[$type]] ?? null;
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
