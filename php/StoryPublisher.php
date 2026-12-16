<?php
declare(strict_types=1);

namespace VkToGpt;

final class StoryPublisher
{
    /** Publish one validated photo. Each write is attempted once. */
    public static function publish(VkClient $client, array $params, string $target, mixed $encoded,
        int $owner, ?\Closure $upload = null): array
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
        if (!in_array($target, ['personal', 'community'], true) || $owner === 0
            || ($target === 'personal' ? $owner < 0 : $owner > 0)
            || ($target === 'community' && ($params['group_id'] ?? null) !== -$owner)
            || ($target === 'personal' && isset($params['group_id']))) {
            throw new \InvalidArgumentException('Invalid story target');
        }
        $server = $client->call('stories.getPhotoUploadServer', $params, $target);
        $url = $server['upload_url'] ?? null;
        if (!is_string($url) || !PhotoPublisher::allowedUrl($url)) {
            throw new \RuntimeException('Invalid VK upload address');
        }
        $mime = $image[2] === IMAGETYPE_JPEG ? 'image/jpeg' : 'image/png';
        $receipt = ($upload ?? PhotoPublisher::upload(...))($url, $bytes, $mime, 'file');
        $result = $receipt['upload_result'] ?? null;
        if (!is_string($result) || $result === '' || strlen($result) > 65536) {
            throw new \RuntimeException('Invalid VK story upload response');
        }
        $saved = $client->call('stories.save', ['upload_results_json' => json_encode(
            [['upload_result' => $result]], JSON_THROW_ON_ERROR)], $target);
        $items = $saved['items'] ?? null;
        if (!is_array($items) || count($items) !== 1 || !is_array($items[0])
            || ($items[0]['owner_id'] ?? null) !== $owner || !is_int($items[0]['id'] ?? null)
            || $items[0]['id'] < 1) {
            throw new \RuntimeException('Invalid VK saved story');
        }
        return ['owner_id' => $owner, 'id' => $items[0]['id']];
    }
}
