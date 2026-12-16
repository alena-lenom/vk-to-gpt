<?php
declare(strict_types=1);

namespace VkToGpt;

final class ReadOnlyTools
{
    public static function definitions(): array
    {
        return json_decode(file_get_contents(__DIR__.'/tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function resolve(string $name, array $args, ?string $personalOwnerId = null, ?string $communityId = null): array
    {
        $tools = array_column(self::definitions(), null, 'name');
        if (!isset($tools[$name])) {
            throw new \InvalidArgumentException('Read-only policy: MCP tool blocked');
        }
        if (array_diff(array_keys($args), array_keys($tools[$name]['inputSchema']['properties']))) {
            throw new \InvalidArgumentException('Unknown argument');
        }
        $int = static function (string $key, int $min, int $max) use ($args): int {
            $value = $args[$key] ?? null;
            if (!is_int($value) || $value < $min || $value > $max) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
            return $value;
        };
        $optional = static fn (string $key, int $min, int $max, mixed $default = null) =>
            array_key_exists($key, $args) ? $int($key, $min, $max) : $default;
        $timestamp = static function (string $key) use ($args): string {
            $value = $args[$key] ?? null;
            if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) || (int) $value > 4102444800) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
            return $value;
        };
        $enum = static function (string $key, array $values, mixed $default) use ($args): mixed {
            $value = array_key_exists($key, $args) ? $args[$key] : $default;
            if ($value !== null && !in_array($value, $values, true)) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
            if ($value === null && array_key_exists($key, $args)) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
            return $value;
        };
        $ids = static function (string $key, int $length, string $pattern) use ($args): string {
            $value = $args[$key] ?? null;
            if (!is_string($value) || strlen($value) > $length || !preg_match($pattern, trim($value))) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
            return trim($value);
        };
        $csv = static function (string $key, array $allowed) use ($args): ?string {
            if (!array_key_exists($key, $args)) {
                return null;
            }
            $value = $args[$key];
            if (!is_string($value) || strlen($value) > 256 || $value === '') {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
            foreach (explode(',', $value) as $item) {
                if (!in_array($item, $allowed, true)) {
                    throw new \InvalidArgumentException('Invalid '.$key);
                }
            }
            return $value;
        };
        $personalOwnerId ??= getenv('VK_PERSONAL_OWNER_ID') ?: null;
        $communityId ??= getenv('VK_COMMUNITY_ID') ?: null;
        $configuredId = static function (?string $value): ?int {
            return is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) && (float) $value <= 2147483647
                ? (int) $value
                : null;
        };
        $personalId = $configuredId($personalOwnerId);
        $communityGroupId = $configuredId($communityId);
        $assertOwner = static function (int $ownerId) use ($personalId, $communityGroupId): void {
            if (($personalId === null || $ownerId !== $personalId)
                && ($communityGroupId === null || $ownerId !== -$communityGroupId)) {
                throw new \InvalidArgumentException('Target is not configured');
            }
        };
        $targetOwner = static function (?string $target) use ($personalId, $communityGroupId): int {
            return match ($target) {
                'personal' => $personalId ?? throw new \InvalidArgumentException('Personal target is not configured'),
                'community' => -($communityGroupId ?? throw new \InvalidArgumentException('Community target is not configured')),
                default => throw new \InvalidArgumentException('Invalid target'),
            };
        };
        $content = static function (array $supportedTypes) use ($enum, $ids): array {
            $type = $enum('content_type', $supportedTypes, null);
            if (!is_string($type)) {
                throw new \InvalidArgumentException('Invalid content_type');
            }
            return [
                'content_type' => $type,
                'content_ids' => $ids('content_ids', 2100, '/^[1-9][0-9]{0,19}(,[1-9][0-9]{0,19}){0,99}$/D'),
            ];
        };
        $group = static fn () => $int('group_id', 1, 2147483647);
        $wall = static fn () => [
            'owner_id' => $int('owner_id', -2147483647, 2147483647),
            'count' => $optional('count', 1, 100, 20),
            'offset' => $optional('offset', 0, 10000000),
        ];
        [$method, $params] = match ($name) {
            'vk_stories_get' => ['stories.get', ['owner_id' => $targetOwner($enum('target', ['personal', 'community'], null))]],
            'vk_video_get' => ['video.get', ['owner_id' => $targetOwner($enum('target', ['personal', 'community'], null)), 'count' => $optional('count', 1, 100, 20), 'offset' => $optional('offset', 0, 10000000, 0)]],
            'vk_wall_get' => ['wall.get', $wall() + ['filter' => $enum('filter', ['all', 'owner', 'others'], null)]],
            'vk_wall_collect' => ['wall.get', ['owner_id' => $int('owner_id', -2147483647, 2147483647), 'limit' => $optional('limit', 1, 300, 100), 'offset' => $optional('offset', 0, 10000000, 0), 'filter' => $enum('filter', ['all', 'owner', 'others'], null)]],
            'vk_sapi_wall_replies' => ['sapi.callback.wall_reply_new', ['group_id' => $group(), 'post_id' => $optional('post_id', 1, 2147483647), 'limit' => $optional('limit', 1, 50, 20), 'since' => $optional('since', 0, 4102444800, 0)]],
            'vk_wall_get_by_id' => ['wall.getById', ['posts' => $ids('posts', 2000, '/^-?\d+_\d+(,-?\d+_\d+)*$/D')]],
            'vk_wall_get_comments' => ['wall.getComments', $wall() + ['post_id' => $int('post_id', 1, 2147483647)]],
            'vk_users_get' => ['users.get', ['user_ids' => $ids('user_ids', 500, '/^\d+(,\d+)*$/D')]],
            'vk_groups_get_by_id' => ['groups.getById', ['group_ids' => (string) $group()]],
            'vk_post_reach' => ['stats.getPostReach', ['owner_id' => -$group(), 'post_ids' => $ids('post_ids', 1000, '/^\d+(,\d+)*$/D')]],
            'vk_stats_get' => ['stats.get', [
                'group_id' => $group(),
                'timestamp_from' => $optional('timestamp_from', 0, 4102444800),
                'timestamp_to' => $optional('timestamp_to', 0, 4102444800),
                'interval' => $enum('interval', ['day', 'week', 'month', 'year', 'all'], 'day'),
            ]],
            'vk_partner_stats_general_total' => ['partnerStats.getGeneralStatsTotal', [
                'owner_id' => $targetOwner($enum('target', ['personal', 'community'], null)),
                'timestamp_from' => $timestamp('timestamp_from'),
                'timestamp_to' => $timestamp('timestamp_to'),
                'filters' => $csv('filters', ['owner', 'post', 'clip', 'video', 'story']),
                'fields' => $csv('fields', ['reach', 'views', 'views_sex', 'views_age', 'views_sex_age', 'views_cities', 'views_countries', 'likes', 'comments', 'shares', 'hides', 'subscribe_action', 'unsubscribe_action', 'friend_action', 'unfriend_action']),
            ]],
            'vk_partner_stats_general_by_period' => ['partnerStats.getGeneralStatsByPeriod', [
                'owner_id' => -$group(),
                'timestamp_from' => $timestamp('timestamp_from'),
                'timestamp_to' => $timestamp('timestamp_to'),
                'interval' => $enum('interval', ['day', 'week', 'month'], null),
                'filters' => $csv('filters', ['owner', 'post', 'clip', 'video', 'story']),
                'fields' => $csv('fields', ['reach', 'views', 'likes', 'comments', 'shares', 'hides', 'subscribe_action', 'unsubscribe_action']),
            ]],
            'vk_partner_stats_content_all_time' => ['partnerStats.getContentStatsAllTime', [
                'owner_id' => $targetOwner($enum('target', ['personal', 'community'], null)),
            ] + $content(['post', 'story'])],
            'vk_partner_stats_content_by_period' => ['partnerStats.getContentStatsByPeriod', [
                'owner_id' => -$group(),
                'timestamp_from' => $timestamp('timestamp_from'),
                'timestamp_to' => $timestamp('timestamp_to'),
            ] + $content(['post', 'clip', 'video', 'story'])],
        };
        switch ($name) {
            case 'vk_wall_get':
            case 'vk_wall_collect':
            case 'vk_wall_get_comments':
                $assertOwner($params['owner_id']);
                break;
            case 'vk_wall_get_by_id':
                $postOwners = array_values(array_unique(array_map(
                    static fn (string $post) => (int) explode('_', $post, 2)[0],
                    explode(',', $params['posts']),
                )));
                if (count($postOwners) !== 1) {
                    throw new \InvalidArgumentException('Posts must belong to one configured wall');
                }
                $assertOwner($postOwners[0]);
                break;
            case 'vk_users_get':
                if ($personalId === null || $params['user_ids'] !== (string) $personalId) {
                    throw new \InvalidArgumentException('Target is not configured');
                }
                break;
            case 'vk_groups_get_by_id':
                if ($communityGroupId === null || $params['group_ids'] !== (string) $communityGroupId) {
                    throw new \InvalidArgumentException('Target is not configured');
                }
                break;
            case 'vk_stats_get':
            case 'vk_sapi_wall_replies':
                if ($communityGroupId === null || $params['group_id'] !== $communityGroupId) {
                    throw new \InvalidArgumentException('Target is not configured');
                }
                break;
            case 'vk_post_reach':
                if ($communityGroupId === null || $params['owner_id'] !== -$communityGroupId) {
                    throw new \InvalidArgumentException('Target is not configured');
                }
                break;
        }
        if (isset($params['timestamp_from'], $params['timestamp_to']) && (int) $params['timestamp_from'] > (int) $params['timestamp_to']) {
            throw new \InvalidArgumentException('Invalid period');
        }
        if (str_starts_with($name, 'vk_partner_stats_')) {
            if (in_array($name, ['vk_partner_stats_general_total', 'vk_partner_stats_content_all_time'], true)) {
                $assertOwner($params['owner_id']);
                if ($params['owner_id'] > 0 && isset($params['filters'])) {
                    throw new \InvalidArgumentException('Filters are only supported for community statistics');
                }
                if ($name === 'vk_partner_stats_content_all_time' && $params['owner_id'] > 0 && $params['content_type'] === 'post') {
                    throw new \InvalidArgumentException('Post statistics are only supported for communities');
                }
            } elseif ($communityGroupId === null || $params['owner_id'] !== -$communityGroupId) {
                throw new \InvalidArgumentException('Target is not configured');
            }
            if (isset($params['timestamp_from'], $params['timestamp_to'])
                && $name !== 'vk_partner_stats_general_total') {
                $maxSeconds = match (true) {
                    $name === 'vk_partner_stats_general_by_period' && $params['interval'] === 'day' => 31 * 86400,
                    $name === 'vk_partner_stats_general_by_period' && $params['interval'] === 'week' => 184 * 86400,
                    $name === 'vk_partner_stats_general_by_period' && $params['interval'] === 'month' => 366 * 86400,
                    default => 366 * 86400,
                };
                if ((int) $params['timestamp_to'] - (int) $params['timestamp_from'] > $maxSeconds) {
                    throw new \InvalidArgumentException('Period exceeds the supported maximum');
                }
            }
        }
        return [$method, array_filter($params, static fn ($value) => $value !== null)];
    }
}
