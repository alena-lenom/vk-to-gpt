<?php
declare(strict_types=1);

namespace VkToGpt;

final class MediaReader
{
    /** Return only identity and basic metadata of the requested owner. */
    public static function read(VkClient $client, string $method, array $params): array
    {
        if (!in_array($method, ['stories.get', 'video.get'], true) || !is_int($params['owner_id'] ?? null)
            || $params['owner_id'] === 0) {
            throw new \InvalidArgumentException('Invalid media request');
        }
        $owner = $params['owner_id'];
        $response = $client->call($method, $params);
        if (!is_array($response) || !isset($response['items']) || !is_array($response['items'])
            || !isset($response['count']) || !is_int($response['count']) || $response['count'] < 0) {
            throw new \RuntimeException('Invalid VK media response');
        }
        $items = [];
        $seen = [];
        $skipped = 0;
        $visit = static function (array $rows, int $depth) use (&$visit, &$items, &$seen, &$skipped, $owner, $method): void {
            if ($depth > 4) {
                ++$skipped;
                return;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) { ++$skipped; continue; }
                if ($method === 'stories.get' && isset($row['grouped']) && is_array($row['grouped'])) {
                    $visit($row['grouped'], $depth + 1);
                }
                $records = $method === 'stories.get' ? ($row['stories'] ?? []) : [$row];
                if (!is_array($records)) { ++$skipped; continue; }
                foreach ($records as $record) {
                    if (!is_array($record) || ($record['owner_id'] ?? null) !== $owner
                        || !is_int($record['id'] ?? null) || $record['id'] <= 0) {
                        ++$skipped;
                        continue;
                    }
                    $id = $record['id'];
                    if (isset($seen[$id])) { ++$skipped; continue; }
                    $seen[$id] = true;
                    $item = ['owner_id' => $owner, 'id' => $id];
                    foreach ($method === 'stories.get' ? ['date', 'expires_at'] : ['date', 'duration', 'views'] as $field) {
                        if (is_int($record[$field] ?? null) && $record[$field] >= 0) {
                            $item[$field] = $record[$field];
                        }
                    }
                    $items[] = $item;
                }
            }
        };
        $visit($response['items'], 0);
        $result = ['reported_total' => $response['count'], 'items' => $items, 'skipped_records' => $skipped];
        if ($method === 'video.get') {
            $offset = $params['offset'] ?? 0;
            $count = count($response['items']);
            $next = $offset + $count;
            $result['next_offset'] = $count > 0 && $next < $response['count'] ? $next : null;
            $result['coverage'] = $offset === 0 && $next >= $response['count'] && $skipped === 0 ? 'COMPLETE' : 'PARTIAL';
        } else {
            // stories.get returns a feed, not a paginated archive.
            $result['coverage'] = 'AVAILABLE_FEED_ONLY';
        }
        return $result;
    }
}
