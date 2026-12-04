<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !isset($argv[1])) {
    fwrite(STDERR, "Usage: php dedupe-config-aliases.php /path/to/shared/config.php\n");
    exit(2);
}

$path = $argv[1];
$source = file_get_contents($path);
if (!is_string($source)) {
    fwrite(STDERR, "CONFIG_READ=failed\n");
    exit(1);
}
$config = require $path;
if (!is_array($config)) {
    fwrite(STDERR, "CONFIG_READ=invalid\n");
    exit(1);
}

$aliases = [
    'VK_SERVICE_KEY' => 'VK_ID_SERVICE_TOKEN',
    'VK_CLIENT_SECRET' => 'VK_ID_CLIENT_SECRET',
];
$removeLines = [];
$tokens = token_get_all($source, TOKEN_PARSE);
foreach ($aliases as $legacy => $canonical) {
    if (!array_key_exists($legacy, $config)) {
        echo $legacy."=missing\n";
        continue;
    }
    if (!array_key_exists($canonical, $config)
        || !is_string($config[$legacy])
        || !is_string($config[$canonical])
        || !hash_equals($config[$canonical], $config[$legacy])) {
        fwrite(STDERR, $legacy."=not-identical; config unchanged\n");
        exit(1);
    }

    $matches = [];
    foreach ($tokens as $token) {
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) continue;
        $literal = $token[1];
        $value = $literal[0] === "'"
            ? str_replace(["\\\\", "\\'"], ["\\", "'"], substr($literal, 1, -1))
            : stripcslashes(substr($literal, 1, -1));
        if ($value === $legacy) $matches[] = $token[2];
    }
    if (count($matches) !== 1) {
        fwrite(STDERR, $legacy."=source-entry-count-unexpected; config unchanged\n");
        exit(1);
    }

    $lines = preg_split('/\R/', $source);
    $lineIndex = $matches[0] - 1;
    $line = $lines[$lineIndex] ?? '';
    $pattern = '/^\h*([\'\"])'.preg_quote($legacy, '/').'\\1\h*=>[^\r\n]*,?\h*(?:(?:\/\/|#)[^\r\n]*)?$/';
    if (!preg_match($pattern, $line)) {
        fwrite(STDERR, $legacy."=not-a-single-line-entry; config unchanged\n");
        exit(1);
    }
    $removeLines[$lineIndex] = true;
}

if ($removeLines === []) {
    echo "CONFIG_ALIASES=already-clean\n";
    exit(0);
}

$expected = $config;
foreach (array_keys($removeLines) as $lineIndex) {
    $trimmed = trim($lines[$lineIndex]);
    if (preg_match('/^[\'\"](VK_SERVICE_KEY|VK_CLIENT_SECRET)[\'\"]/', $trimmed, $match)) {
        unset($expected[$match[1]]);
    }
}
$newLines = array_values(array_filter($lines, static fn (string $_, int $index): bool => !isset($removeLines[$index]), ARRAY_FILTER_USE_BOTH));
$updated = implode("\n", $newLines);
if (str_ends_with($source, "\n") && !str_ends_with($updated, "\n")) $updated .= "\n";

try {
    token_get_all($updated, TOKEN_PARSE);
} catch (ParseError) {
    fwrite(STDERR, "CONFIG_PARSE=failed; config unchanged\n");
    exit(1);
}

$directory = dirname($path);
$temporary = tempnam($directory, '.config-');
$backup = tempnam(sys_get_temp_dir(), 'vk-config-backup-');
if (!is_string($temporary) || !is_string($backup)) {
    fwrite(STDERR, "CONFIG_TEMP=failed; config unchanged\n");
    exit(1);
}
$mode = fileperms($path) & 0777;
if (file_put_contents($temporary, $updated, LOCK_EX) !== strlen($updated)
    || !chmod($temporary, $mode)
    || !copy($path, $backup)
    || !chmod($backup, 0600)) {
    @unlink($temporary);
    @unlink($backup);
    fwrite(STDERR, "CONFIG_STAGE=failed; config unchanged\n");
    exit(1);
}

$written = false;
try {
    $after = require $temporary;
    if ($after !== $expected) throw new RuntimeException('Candidate configuration differs');
    if (!rename($temporary, $path)) throw new RuntimeException('Atomic replacement failed');
    $written = true;
    $verified = require $path;
    if ($verified !== $expected) throw new RuntimeException('Installed configuration differs');
} catch (Throwable) {
    if ($written) {
        copy($backup, $path);
        chmod($path, $mode);
    }
    @unlink($temporary);
    @unlink($backup);
    fwrite(STDERR, "CONFIG_UPDATE=failed; original restored\n");
    exit(1);
}

@unlink($backup);
foreach (array_keys($removeLines) as $lineIndex) {
    $trimmed = trim($lines[$lineIndex]);
    if (preg_match('/^[\'\"](VK_SERVICE_KEY|VK_CLIENT_SECRET)[\'\"]/', $trimmed, $match)) {
        echo 'REMOVED_'.$match[1]."=yes\n";
    }
}
echo "CONFIG_UPDATE=verified\n";
