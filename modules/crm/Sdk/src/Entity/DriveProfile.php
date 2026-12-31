<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entity;

use InvalidArgumentException;

/**
 * Declarative entity drive (Files) profile (`CF-16`): lazily provisioned entity folder, optional
 * default subfolders and principal-group URN based ACL synchronisation.
 */
final readonly class DriveProfile
{
    private const string PROFILE_CODE_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';

    private const int MAX_SUBFOLDER_LENGTH = 255;

    /**
     * @param list<string> $defaultSubfolders Unique, single-level folder names
     *
     * @throws InvalidArgumentException when the profile code or a subfolder name is malformed
     */
    public function __construct(
        public bool $enabled,
        public string $profileCode = 'entity_drive',
        public array $defaultSubfolders = [],
        public bool $usesPrincipalGroupUrn = false,
    ) {
        if (preg_match(self::PROFILE_CODE_PATTERN, $profileCode) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'DriveProfile profileCode "%s" must be lowercase snake_case (2..64 chars).',
                $profileCode,
            ));
        }

        self::assertSubfolders($defaultSubfolders);
    }

    /**
     * Runtime guard: list shape and element types are re-checked beyond static typing.
     *
     * @param array<mixed> $folders
     */
    private static function assertSubfolders(array $folders): void
    {
        if (! array_is_list($folders)) {
            throw new InvalidArgumentException('DriveProfile defaultSubfolders must be a list.');
        }

        $seen = [];
        foreach ($folders as $folder) {
            if (! is_string($folder) || trim($folder) === '' || strlen($folder) > self::MAX_SUBFOLDER_LENGTH) {
                throw new InvalidArgumentException('DriveProfile defaultSubfolders entries must be non-empty names up to 255 bytes.');
            }

            if (str_contains($folder, '/') || str_contains($folder, '\\') || $folder === '.' || $folder === '..') {
                throw new InvalidArgumentException(sprintf(
                    'DriveProfile subfolder "%s" must be a single-level name without path separators.',
                    $folder,
                ));
            }

            if (isset($seen[$folder])) {
                throw new InvalidArgumentException(sprintf('DriveProfile subfolder "%s" is duplicated.', $folder));
            }

            $seen[$folder] = true;
        }
    }
}
