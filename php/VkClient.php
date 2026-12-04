<?php
declare(strict_types=1);

namespace VkToGpt;

final class VkApiException extends \RuntimeException
{
    public function __construct(
        public readonly ?int $vkCode,
        public readonly ?string $credentialType = null,
    ) {
        parent::__construct($vkCode === null ? 'VK API transport or response failure' : 'VK API error '.$vkCode);
    }
}

final class MissingVkCredentialException extends \RuntimeException {}

final class VkClient
{
    private const METHODS = [
        'users.get', 'groups.getById', 'wall.get', 'wall.getById',
        'wall.getComments', 'stats.get', 'stats.getPostReach',
    ];
    private const WRITES = ['wall.post', 'wall.edit', 'wall.createComment'];

    /**
     * VKCOM vk-api-schema 5.199 access_token_type, represented as credential
     * classes configured by this server. Source: https://github.com/VKCOM/vk-api-schema/tree/333481bd082ad747d4873ef4a77f9247097eeef0 .
     * Target-specific policy chooses one configured credential from only the
     * types accepted by the method.
     */
    private const METHOD_TOKEN_TYPES = [
        'users.get' => ['user', 'group', 'service'],
        'groups.getById' => ['user', 'group', 'service'],
        'wall.get' => ['user', 'service'],
        'wall.getById' => ['user', 'service'],
        'wall.getComments' => ['user', 'service'],
        'stats.get' => ['user'],
        'stats.getPostReach' => ['user'],
        'wall.post' => ['user'],
        'wall.edit' => ['user'],
        'wall.createComment' => ['user', 'group'],
    ];

    private const ENV_BY_TYPE = [
        'user' => 'VK_USER_TOKEN',
        'group' => 'VK_COMMUNITY_TOKEN',
        'service' => 'VK_ID_SERVICE_TOKEN',
    ];
