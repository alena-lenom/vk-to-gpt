<?php
declare(strict_types=1);

namespace VkToGpt;

final class PhotoPublisher
{
    /** Publish only after validating the entire input. No write is retried. */
    public static function publish(VkClient $client, array $params, string $target, mixed $encoded, ?\Closure $upload = null): mixed
    {
        if (!is_string($encoded) || strlen($encoded) > 5592408) {
            throw new \InvalidArgumentException('Invalid photo size');
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 4194304 || base64_encode($bytes) !== $encoded) {
            throw new \InvalidArgumentException('Invalid photo encoding or size');
        }
        $image = @getimagesizefromstring($bytes);
        if (!is_array($image) || !in_array($image[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
            || $image[0] < 1 || $image[1] < 1 || $image[0] > 12000 || $image[1] > 12000
            || $image[0] * $image[1] > 40000000) {
            throw new \InvalidArgumentException('Invalid photo format or dimensions');
        }
        $owner = $params['owner_id'] ?? null;
        if (!is_int($owner) || !in_array($target, ['personal', 'community'], true)
            || ($target === 'personal' ? $owner <= 0 : $owner >= 0)) {
            throw new \InvalidArgumentException('Invalid photo target');
        }
        $destination = $target === 'community' ? ['group_id' => -$owner] : ['user_id' => $owner];
        $server = $client->call('photos.getWallUploadServer',
            $target === 'community' ? ['group_id' => -$owner] : [], $target);
        $url = $server['upload_url'] ?? null;
        if (!is_string($url) || !self::allowedUrl($url)) {
            throw new \RuntimeException('Invalid VK upload address');
        }
        $mime = $image[2] === IMAGETYPE_JPEG ? 'image/jpeg' : 'image/png';
        $receipt = ($upload ?? self::upload(...))($url, $bytes, $mime);
        if (!is_array($receipt) || !is_string($receipt['photo'] ?? null) || $receipt['photo'] === ''
            || !is_string($receipt['hash'] ?? null) || $receipt['hash'] === ''
            || !isset($receipt['server']) || !ctype_digit((string) $receipt['server'])) {
            throw new \RuntimeException('Invalid VK upload response');
        }
        $saved = $client->call('photos.saveWallPhoto', $destination + [
            'server' => (int) $receipt['server'], 'photo' => $receipt['photo'], 'hash' => $receipt['hash'],
        ], $target);
        $photo = $saved[0] ?? null;
        if (!is_array($photo) || !is_int($photo['owner_id'] ?? null) || $photo['owner_id'] === 0
            || !is_int($photo['id'] ?? null) || $photo['id'] <= 0 || $photo['owner_id'] !== $owner) {
            throw new \RuntimeException('Invalid VK saved photo');
        }
        $attachment = 'photo'.$photo['owner_id'].'_'.$photo['id'];
        if (!empty($photo['access_key'])) {
            if (!is_string($photo['access_key']) || !preg_match('/^[a-zA-Z0-9_]+$/D', $photo['access_key'])) {
                throw new \RuntimeException('Invalid VK photo access key');
            }
            $attachment .= '_'.$photo['access_key'];
        }
        $params['attachments'] = $attachment;
        return $client->call('wall.post', $params, $target);
    }

    public static function allowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        return (bool) preg_match('/^(?:[a-z0-9-]+\.)+vk\.(?:com|ru)$/D', $host);
    }

    public static function upload(string $url, string $bytes, string $mime, string $field = 'photo'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'vkphoto-');
        if ($path === false) {
            throw new \RuntimeException('Cannot create temporary photo');
        }
        try {
            if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw new \RuntimeException('Cannot write temporary photo');
            }
            $curl = curl_init($url);
            try {
                curl_setopt_array($curl, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => [$field => new \CURLFile($path, $mime, match ($mime) { 'image/jpeg' => 'photo.jpg', 'image/png' => 'photo.png', 'video/mp4' => 'video.mp4', default => throw new \RuntimeException('Invalid upload MIME') })],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => 60,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $response = curl_exec($curl);
                $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if (!is_string($response) || $status < 200 || $status >= 300) {
                    throw new \RuntimeException('VK photo upload failed');
                }
                $receipt = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($receipt)) {
                    throw new \RuntimeException('Invalid VK upload response');
                }
                return $receipt;
            } finally {
                curl_close($curl);
            }
        } finally {
            unlink($path);
        }
    }
}
