<?php
declare(strict_types=1);

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDOUT, "OAuth flow: skipped (PDO SQLite unavailable)\n");
    exit(0);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/php/OAuthHttp.php';
require dirname(__DIR__, 2).'/php/VkIdTokenStore.php';

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use VkToGpt\OAuth\Owner;
use VkToGpt\OAuth\Store;

function assertOAuth(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('OAuth flow check failed: '.$message);
}

$directory = sys_get_temp_dir().'/vk-to-gpt-oauth-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$vkidDbPath = $directory.'/vkid.sqlite';
$legacyVkidDb = new PDO('sqlite:'.$vkidDbPath);
$legacyVkidDb->exec("CREATE TABLE vkid_tokens (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    access_token TEXT NOT NULL,
    refresh_token TEXT NOT NULL DEFAULT '',
    expires_at INTEGER NOT NULL DEFAULT 0,
    updated_at INTEGER NOT NULL DEFAULT 0
)");
$legacyVkidDb->exec("INSERT INTO vkid_tokens (id, access_token, refresh_token, expires_at, updated_at)
    VALUES (1, 'existing-access-token', 'existing-refresh-token', ".(time() + 3600).", ".time().')');
unset($legacyVkidDb);
$vkidStore = new VkToGpt\VkIdTokenStore($vkidDbPath, 'test-client-id', null);
assertOAuth($vkidStore->freshAccessToken() === 'existing-access-token', 'migrate existing VK ID token table');
$vkidDb = new PDO('sqlite:'.$vkidDbPath);
$vkidColumns = $vkidDb->query('PRAGMA table_info(vkid_tokens)')->fetchAll(PDO::FETCH_COLUMN, 1);
assertOAuth(in_array('device_id', $vkidColumns, true), 'add missing VK ID device_id column');
$vkidStore->saveToken('updated-access-token', 'updated-refresh-token', 3600, 'test-device');
$vkidRow = $vkidDb->query('SELECT access_token, refresh_token, device_id FROM vkid_tokens WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
assertOAuth($vkidRow === [
    'access_token' => 'updated-access-token',
    'refresh_token' => 'updated-refresh-token',
    'device_id' => 'test-device',
], 'save VK ID tokens after schema migration');
unset($vkidDb, $vkidStore);
$privatePath = $directory.'/private.pem';
$publicPath = $directory.'/public.pem';
try {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    assertOAuth($key !== false && openssl_pkey_export($key, $privatePem), 'generate signing key');
    $details = openssl_pkey_get_details($key);
    assertOAuth(is_array($details) && isset($details['key']), 'export verification key');
    file_put_contents($privatePath, $privatePem, LOCK_EX);
    file_put_contents($publicPath, $details['key'], LOCK_EX);
    chmod($privatePath, 0600);
    chmod($publicPath, 0600);

    $store = Store::open($directory.'/oauth.sqlite');
    $redirect = 'https://chatgpt.com/connector/oauth/test_callback';
    $clientId = $store->registerClient('OAuth flow test', [$redirect]);
    $server = VkToGpt\OAuth\authorizationServer($store, $privatePath, base64_encode(random_bytes(32)));
    $verifier = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-._~';
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $params = [
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
        'response_type' => 'code',
        'scope' => 'vk.read vk.write',
        'state' => 'csrf-state-test',
        'resource' => VkToGpt\OAuth\RESOURCE,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ];
    $authorization = VkToGpt\OAuth\validateAuthorizationRequest(
        $server,
        new ServerRequest('GET', VkToGpt\OAuth\ISSUER.'/oauth/authorize'),
        $params,
    );
    $authorization->setUser(new Owner());
    $authorization->setAuthorizationApproved(true);
    $redirectResponse = VkToGpt\OAuth\issuerParameter($server->completeAuthorizationRequest($authorization, new Response()));
    parse_str((string)parse_url($redirectResponse->getHeaderLine('Location'), PHP_URL_QUERY), $returned);
    assertOAuth(($returned['state'] ?? null) === $params['state'] && ($returned['iss'] ?? null) === VkToGpt\OAuth\ISSUER, 'authorization response state and issuer');
    assertOAuth(is_string($returned['code'] ?? null), 'authorization code issued');

    $tokenRequest = static fn(array $body): ServerRequest => (new ServerRequest('POST', VkToGpt\OAuth\ISSUER.'/oauth/token'))
        ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
        ->withParsedBody($body);
    $issuedResponse = $server->respondToAccessTokenRequest($tokenRequest([
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
        'code' => $returned['code'],
        'code_verifier' => $verifier,
        'resource' => VkToGpt\OAuth\RESOURCE,
    ]), new Response());
    $issued = json_decode((string)$issuedResponse->getBody(), true, 16, JSON_THROW_ON_ERROR);
    assertOAuth(is_string($issued['access_token'] ?? null) && is_string($issued['refresh_token'] ?? null), 'access and refresh tokens issued');

    $jwt = Configuration::forAsymmetricSigner(new Sha256(), InMemory::plainText('empty', 'empty'), InMemory::file('file://'.$publicPath))
        ->parser()->parse($issued['access_token']);
    $claims = $jwt->claims();
    assertOAuth($claims->get('iss') === VkToGpt\OAuth\ISSUER, 'issuer claim');
    assertOAuth($claims->get('resource') === VkToGpt\OAuth\RESOURCE, 'resource claim');
    assertOAuth(in_array(VkToGpt\OAuth\RESOURCE, $claims->get('aud'), true), 'resource audience');
    assertOAuth($claims->get('scopes') === ['vk.read', 'vk.write'], 'scope claims');

    $validated = VkToGpt\OAuth\resourceServer($store, $publicPath)->validateAuthenticatedRequest(
        (new ServerRequest('POST', VkToGpt\OAuth\RESOURCE.'/mcp'))->withHeader('Authorization', 'Bearer '.$issued['access_token']),
    );
    assertOAuth($validated->getAttribute('oauth_user_id') === 'vk-to-gpt-owner', 'signed access token validation');

    $sessions = $directory.'/mcp-sessions';
    mkdir($sessions, 0700);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
    assertOAuth(is_resource($socket), 'reserve local HTTP port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr((string)strrchr((string)$address, ':'), 1);
    $environment = getenv();
    assertOAuth(is_array($environment), 'read test process environment');
    $environment = array_merge($environment, [
        'MCP_BEARER_TOKEN' => 'local-static-bearer-for-oauth-test',
        'MCP_ALLOWED_HOST' => '127.0.0.1',
        'MCP_SESSION_DIR' => $sessions,
        'MCP_OAUTH_SESSION_DIR' => $sessions,
        'MCP_OAUTH_DB' => $directory.'/oauth.sqlite',
        'MCP_OAUTH_PRIVATE_KEY' => $privatePath,
        'MCP_OAUTH_PUBLIC_KEY' => $publicPath,
        'MCP_OAUTH_ENCRYPTION_KEY' => base64_encode(random_bytes(32)),
        'VK_TO_GPT_TEST_DIAGNOSTICS' => '1',
        'VK_ID_SERVICE_TOKEN' => '', 'VK_USER_TOKEN' => '', 'VK_COMMUNITY_TOKEN' => '',
        'VK_PERSONAL_OWNER_ID' => '', 'VK_COMMUNITY_ID' => '',
    ]);
    $publicDirectory = realpath(dirname(__DIR__, 2).'/public');
    $routerPath = $directory.'/router.php';
    file_put_contents($routerPath, "<?php\n\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);\nif (\$path === '/mcp') { require ".var_export($publicDirectory.'/mcp.php', true)."; return true; }\nif (\$path === '/oauth/authorize') { require ".var_export($publicDirectory.'/oauth.php', true)."; return true; }\nreturn false;\n", LOCK_EX);
    $serverProcess = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:'.$port, $routerPath],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
        $serverPipes,
        dirname(__DIR__, 2),
        $environment,
    );
    assertOAuth(is_resource($serverProcess), 'start local MCP HTTP server');
    try {
        $baseUrl = 'http://127.0.0.1:'.$port.'/mcp';
        $headers = "Host: 127.0.0.1\r\nAuthorization: Bearer incorrect-test-token\r\n";
        $http = stream_context_create(['http' => ['method' => 'GET', 'header' => $headers, 'ignore_errors' => true, 'timeout' => 3]]);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            @file_get_contents($baseUrl, false, $http);
            if (isset($http_response_header[0])) break;
            usleep(100000);
        }
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match) ? (int)$match[1] : 0;
        $phase = '';
        $errorType = '';
        foreach ($http_response_header ?? [] as $header) {
            if (stripos($header, 'X-VK-to-GPT-Test-Phase:') === 0) $phase = trim(substr($header, strlen('X-VK-to-GPT-Test-Phase:')));
            if (stripos($header, 'X-VK-to-GPT-Test-Error:') === 0) $errorType = rawurldecode(trim(substr($header, strlen('X-VK-to-GPT-Test-Error:'))));
        }
        assertOAuth($status === 401, 'invalid bearer rejected over HTTP (got '.$status.($phase === '' ? '' : ', phase '.$phase).($errorType === '' ? '' : ', '.$errorType).')');

        $authUrl = 'http://127.0.0.1:'.$port.'/oauth/authorize?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $http = stream_context_create(['http' => ['method' => 'GET', 'header' => "Host: 127.0.0.1\r\nOrigin: https://chatgpt.com\r\n", 'ignore_errors' => true, 'timeout' => 3]]);
        $authPage = file_get_contents($authUrl, false, $http);
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match) ? (int)$match[1] : 0;
        assertOAuth($status === 200 && is_string($authPage) && str_contains($authPage, 'name="owner_secret"'), 'ChatGPT-origin authorization page (got '.$status.')');

        $initialize = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'oauth-smoke', 'version' => '1'],
        ]], JSON_THROW_ON_ERROR);
        $http = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Host: 127.0.0.1\r\nAuthorization: Bearer ".$issued['access_token']."\r\nContent-Type: application/json\r\nAccept: application/json, text/event-stream\r\nMCP-Protocol-Version: 2025-06-18\r\n",
            'content' => $initialize, 'ignore_errors' => true, 'timeout' => 5,
        ]]);
        $body = file_get_contents($baseUrl, false, $http);
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match) ? (int)$match[1] : 0;
        assertOAuth($status === 200 && is_string($body) && str_contains($body, '"result"'), 'OAuth token initializes MCP over HTTP (got '.$status.')');
    } finally {
        proc_terminate($serverProcess);
        proc_close($serverProcess);
    }

    $refreshedResponse = $server->respondToAccessTokenRequest($tokenRequest([
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $issued['refresh_token'],
        'resource' => VkToGpt\OAuth\RESOURCE,
    ]), new Response());
    $refreshed = json_decode((string)$refreshedResponse->getBody(), true, 16, JSON_THROW_ON_ERROR);
    assertOAuth(is_string($refreshed['access_token'] ?? null), 'refresh exchange');
    echo "OAuth flow: authorization code, PKCE, resource audience and refresh passed\n";
} finally {
    unset($server, $store);
    foreach (glob($directory.'/*') ?: [] as $file) if (is_file($file)) @unlink($file);
    @rmdir($directory);
}
