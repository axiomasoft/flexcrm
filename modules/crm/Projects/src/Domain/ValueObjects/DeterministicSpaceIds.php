<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/** Local reservations for NOT NULL columns. Only a signed receipt identifies a resource. */
final readonly class DeterministicSpaceIds
{
    public const string ENTITY_DRIVE_NAMESPACE_UUID = '018f1500-0000-7000-8000-00000000d417';

    public const string DRIVE_NAMESPACE_UUID = '018f1500-0000-7000-8000-00000000d41e';

    public const string CHAT_SPACE_NAMESPACE_UUID = '018f1500-0000-7000-8000-00000000c4a7';

    public const string FEED_GROUP_NAMESPACE_UUID = '018f1500-0000-7000-8000-00000000feed';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        public string $driveId,
        public string $chatSpaceId,
        public string $feedGroupId,
    ) {
        self::assertValidUuid($driveId, 'driveId');
        self::assertValidUuid($chatSpaceId, 'chatSpaceId');
        self::assertValidUuid($feedGroupId, 'feedGroupId');
    }

    #[\NoDiscard]
    public static function forProject(string $accountId, string $projectId, ?string $companyId = null): self
    {
        $normalizedAccount = self::normalizeUuid($accountId, 'accountId');
        $normalizedProject = self::normalizeUuid($projectId, 'projectId');
        $seed = $normalizedAccount.':'.$normalizedProject;

        return new self(
            driveId: $companyId === null
                ? self::uuidV5(self::DRIVE_NAMESPACE_UUID, $seed)
                : self::uuidV5(self::ENTITY_DRIVE_NAMESPACE_UUID, $normalizedAccount.':'.self::normalizeUuid($companyId, 'companyId').':entity_drive:projects.project:'.$normalizedProject),
            chatSpaceId: self::uuidV5(self::CHAT_SPACE_NAMESPACE_UUID, $seed),
            feedGroupId: self::uuidV5(self::FEED_GROUP_NAMESPACE_UUID, $seed),
        );
    }

    /**
     * @return array{drive_id: string, chat_space_id: string, feed_group_id: string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'drive_id' => $this->driveId,
            'chat_space_id' => $this->chatSpaceId,
            'feed_group_id' => $this->feedGroupId,
        ];
    }

    #[\NoDiscard]
    public static function uuidV5(string $namespaceUuid, string $name): string
    {
        $normalizedNs = self::normalizeUuid($namespaceUuid, 'namespaceUuid');
        $nsBytes = hex2bin(str_replace('-', '', $normalizedNs));
        if ($nsBytes === false || strlen($nsBytes) !== 16) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_uuid_namespace',
                'Invalid UUIDv5 namespace.',
            );
        }

        $hash = sha1($nsBytes.$name, true);
        $bytes = substr($hash, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    private static function normalizeUuid(string $uuid, string $field): string
    {
        $trimmed = strtolower(trim($uuid));
        self::assertValidUuid($trimmed, $field);

        return $trimmed;
    }

    private static function assertValidUuid(string $uuid, string $field): void
    {
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_uuid',
                sprintf('Field "%s" must be a canonical UUID.', $field),
                context: ['field' => $field],
            );
        }
    }
}
