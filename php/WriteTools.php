<?php
declare(strict_types=1);

namespace VkToGpt;

final class WriteTools
{
    public static function definitions(): array
    {
        return [
            [
                'name' => 'vk_wall_post',
                'description' => 'Publish a text post to the configured personal page or community wall.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16000],
                    ],
                    'required' => ['target', 'message'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_wall_post_photo',
                'description' => 'Publish one JPEG or PNG with text to the configured wall. Uploads and saves the photo before posting.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16000],
                        'photo_base64' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5592408],
                    ],
                    'required' => ['target', 'message', 'photo_base64'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_video_save_link',
                'description' => 'Save an externally hosted video link to the configured video library. Does not post to the wall.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'link' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2048],
                        'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                    ],
                    'required' => ['target', 'link', 'name'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_story_publish_photo',
                'description' => 'Publish one photo story to the configured personal page or community.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'photo_base64' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5592408],
                    ],
                    'required' => ['target', 'photo_base64'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_story_publish_video',
                'description' => 'Publish one video story to the configured personal page or community.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'video_base64' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5592408],
                    ],
                    'required' => ['target', 'video_base64'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_video_upload',
                'description' => 'Upload one MP4 to the configured video library without posting to the wall.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                        'video_base64' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5592408],
                    ],
                    'required' => ['target', 'video_base64', 'name'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_wall_edit',
                'description' => 'Edit the text of a post on the configured personal page or community wall.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'post_id' => ['type' => 'integer', 'minimum' => 1],
                        'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16000],
                    ],
                    'required' => ['target', 'post_id', 'message'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'vk_wall_create_comment',
                'description' => 'Add a comment or reply on a post on the configured personal or community wall.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'enum' => ['personal', 'community']],
                        'post_id' => ['type' => 'integer', 'minimum' => 1],
                        'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16000],
                        'reply_to_comment' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['target', 'post_id', 'message'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public static function resolve(string $name, array $args, ?string $personalOwnerId, ?string $communityId): array
    {
        $definitions = array_column(self::definitions(), null, 'name');
        if (!isset($definitions[$name])) {
            throw new \InvalidArgumentException('Unknown write tool');
        }
        if (array_diff(array_keys($args), array_keys($definitions[$name]['inputSchema']['properties']))) {
            throw new \InvalidArgumentException('Unknown argument');
        }
        $target = $args['target'] ?? null;
        if (!in_array($target, ['personal', 'community'], true)) {
            throw new \InvalidArgumentException('Invalid target');
        }
        if ($target === 'personal') {
            if (!is_string($personalOwnerId) || !preg_match('/^[1-9][0-9]*$/D', $personalOwnerId)) {
                throw new \InvalidArgumentException('Personal wall is not configured');
            }
            if ((float) $personalOwnerId > 2147483647) {
                throw new \InvalidArgumentException('Invalid personal owner ID');
            }
            $ownerId = (int) $personalOwnerId;
        } else {
            if (!is_string($communityId) || !preg_match('/^[1-9][0-9]*$/D', $communityId)) {
                throw new \InvalidArgumentException('Community wall is not configured');
            }
            if ((float) $communityId > 2147483647) {
                throw new \InvalidArgumentException('Invalid community ID');
            }
            $ownerId = -(int) $communityId;
        }

        if ($name === 'vk_video_save_link') {
            $link = $args['link'] ?? null;
            $title = $args['name'] ?? null;
            $url = is_string($link) ? parse_url($link) : false;
            if (!is_string($link) || strlen($link) > 2048 || !is_array($url)
                || strtolower($url['scheme'] ?? '') !== 'https' || empty($url['host'])
                || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
                || !is_string($title) || trim($title) === ''
                || preg_match_all('/./us', $title, $chars) === false || count($chars[0]) > 200) {
                throw new \InvalidArgumentException('Invalid video link or name');
            }
            $params = ['link' => $link, 'name' => trim($title), 'wallpost' => 0];
            if ($target === 'community') $params['group_id'] = -$ownerId;
            return ['video.save', $params, $target];
        }

        if ($name === 'vk_video_upload') {
            $title = $args['name'] ?? null;
            if (!is_string($title) || trim($title) === '' || strlen($title) > 200
                || !is_string($args['video_base64'] ?? null)) throw new \InvalidArgumentException('Invalid video');
            $params = ['name' => trim($title), 'wallpost' => 0];
            if ($target === 'community') $params['group_id'] = -$ownerId;
            return ['video.save', $params, $target];
        }
        if ($name === 'vk_story_publish_video') {
            if (!is_string($args['video_base64'] ?? null)) throw new \InvalidArgumentException('Invalid video');
            $params = $target === 'community' ? ['group_id' => -$ownerId] : ['add_to_news' => 1];
            return ['stories.getVideoUploadServer', $params, $target];
        }
        if ($name === 'vk_story_publish_photo') {
            if (!is_string($args['photo_base64'] ?? null)) throw new \InvalidArgumentException('Invalid photo');
            $params = $target === 'community' ? ['group_id' => -$ownerId] : ['add_to_news' => 1];
            return ['stories.getPhotoUploadServer', $params, $target];
        }

        $message = $args['message'] ?? null;
        if (!is_string($message) || trim($message) === '' || preg_match_all('/./us', $message, $matches) === false || count($matches[0]) > 16000) {
            throw new \InvalidArgumentException('Invalid message');
        }
        if ($name === 'vk_wall_create_comment') {
            $postId = $args['post_id'] ?? null;
            if (!is_int($postId) || $postId < 1 || $postId > 2147483647) {
                throw new \InvalidArgumentException('Invalid post_id');
            }
            $params = [
                'owner_id' => $ownerId,
                'post_id' => $postId,
                'message' => trim($message),
                'guid' => bin2hex(random_bytes(16)),
            ];
            if (array_key_exists('reply_to_comment', $args)) {
                $replyTo = $args['reply_to_comment'];
                if (!is_int($replyTo) || $replyTo < 1 || $replyTo > 2147483647) {
                    throw new \InvalidArgumentException('Invalid reply_to_comment');
                }
                $params['reply_to_comment'] = $replyTo;
            }
            return ['wall.createComment', $params, $target];
        }

        if ($name === 'vk_wall_post' || $name === 'vk_wall_post_photo') {
            $params = ['owner_id' => $ownerId, 'message' => trim($message), 'random_id' => random_int(1, 2147483647)];
            if ($target === 'community') {
                $params['from_group'] = 1;
            }
            return ['wall.post', $params, $target];
        }
        $postId = $args['post_id'] ?? null;
        if (!is_int($postId) || $postId < 1 || $postId > 2147483647) {
            throw new \InvalidArgumentException('Invalid post_id');
        }
        return ['wall.edit', ['owner_id' => $ownerId, 'post_id' => $postId, 'message' => trim($message)], $target];
    }

    public static function names(): array
    {
        return array_column(self::definitions(), 'name');
    }
}
