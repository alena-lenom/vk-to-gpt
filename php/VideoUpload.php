<?php
declare(strict_types=1);

namespace VkToGpt;

final class IncompleteVideoUploadException extends \RuntimeException
{
    public function __construct(public readonly int $ownerId, public readonly int $videoId)
    {
        parent::__construct('Video created; upload not confirmed');
    }
}

final class VideoUpload
{
    /** Validate a bounded MP4 container before any write. */
    public static function decode(mixed $encoded): string
    {
        if (!is_string($encoded) || strlen($encoded) > 5592408) {
            throw new \InvalidArgumentException('Invalid video size');
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) < 16 || strlen($bytes) > 4194304
            || base64_encode($bytes) !== $encoded || substr($bytes, 4, 4) !== 'ftyp') {
            throw new \InvalidArgumentException('Invalid MP4 encoding or container');
        }
        $size = unpack('N', substr($bytes, 0, 4))[1];
        if ($size < 16 || $size > strlen($bytes) || !in_array(substr($bytes, 8, 4),
            ['isom','iso2','mp41','mp42','avc1','M4V '], true)) {
            throw new \InvalidArgumentException('Unsupported MP4 container');
        }
        $offset = 0;
        $found = [];
        while ($offset + 8 <= strlen($bytes)) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            if ($length < 8 || $length > strlen($bytes) - $offset) throw new \InvalidArgumentException('Invalid MP4 box');
            $found[substr($bytes, $offset + 4, 4)] = true;
            $offset += $length;
        }
        if ($offset !== strlen($bytes) || !isset($found['moov'], $found['mdat'])) {
            throw new \InvalidArgumentException('Incomplete MP4 container');
        }
        return $bytes;
    }

    public static function story(VkClient $client, array $params, string $target, int $owner,
        mixed $encoded, ?\Closure $upload = null): array
    {
        $bytes = self::decode($encoded);
        if (!in_array($target, ['personal','community'], true) || $owner === 0
            || ($target === 'personal' ? $owner < 0 : $owner > 0)
            || ($target === 'community' && ($params['group_id'] ?? null) !== -$owner)
            || ($target === 'personal' && isset($params['group_id']))) {
            throw new \InvalidArgumentException('Invalid story target');
        }
        $server = $client->call('stories.getVideoUploadServer', $params, $target);
        $url = $server['upload_url'] ?? null;
        if (!is_string($url) || !PhotoPublisher::allowedUrl($url)) throw new \RuntimeException('Invalid VK upload address');
        $receipt = ($upload ?? PhotoPublisher::upload(...))($url, $bytes, 'video/mp4', 'file');
        $result = $receipt['upload_result'] ?? null;
        if (!is_string($result) || $result === '' || strlen($result) > 65536) throw new \RuntimeException('Invalid VK story upload response');
        $saved = $client->call('stories.save', ['upload_results_json' => json_encode(
            [['upload_result' => $result]], JSON_THROW_ON_ERROR)], $target);
        $items = $saved['items'] ?? null;
        if (!is_array($items) || count($items) !== 1 || !is_array($items[0])
            || ($items[0]['owner_id'] ?? null) !== $owner || !is_int($items[0]['id'] ?? null) || $items[0]['id'] < 1) {
            throw new \RuntimeException('Invalid VK saved story');
        }
        return ['owner_id' => $owner, 'id' => $items[0]['id']];
    }

    public static function upload(VkClient $client, array $params, string $target, int $owner,
        mixed $encoded, ?\Closure $upload = null): array
    {
        $bytes = self::decode($encoded);
        if (!in_array($target, ['personal','community'], true) || $owner === 0
            || ($target === 'personal' ? $owner < 0 : $owner > 0)
            || ($target === 'community' && ($params['group_id'] ?? null) !== -$owner)
            || ($target === 'personal' && isset($params['group_id']))) {
            throw new \InvalidArgumentException('Invalid video target');
        }
        $saved = $client->call('video.save', $params, $target);
        if (!is_array($saved) || ($saved['owner_id'] ?? null) !== $owner
            || !is_int($saved['video_id'] ?? null) || $saved['video_id'] < 1) {
            throw new \RuntimeException('Invalid VK video upload session');
        }
        $videoId = $saved['video_id'];
        try {
            if (!is_string($saved['upload_url'] ?? null) || !PhotoPublisher::allowedUrl($saved['upload_url'])) {
                throw new \RuntimeException('Invalid VK upload address');
            }
            $receipt = ($upload ?? PhotoPublisher::upload(...))($saved['upload_url'], $bytes, 'video/mp4', 'video_file');
            if (!is_array($receipt) || isset($receipt['error']) || !isset($receipt['video_id'])
                || !is_scalar($receipt['video_id']) || (string)$receipt['video_id'] !== (string)$videoId) {
                throw new \RuntimeException('Invalid VK video upload response');
            }
        } catch (\Throwable) {
            // The provider may already have created or received the video. Never retry automatically.
            throw new IncompleteVideoUploadException($owner, $videoId);
        }
        return ['owner_id' => $owner, 'video_id' => $saved['video_id']];
    }
}
