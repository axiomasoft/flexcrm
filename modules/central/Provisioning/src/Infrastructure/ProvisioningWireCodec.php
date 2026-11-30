<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use JsonException;

/** @internal Shared by the signed request parser and its contract tests. */
final class ProvisioningWireCodec
{
    public static function canonical(string $body): string
    {
        try {
            return (new JcsCanonicalizer())->canonicalize($body, zeroFloat: true);
        } catch (JsonException) {
            throw ProvisionAccountCommand::problem('invalid_json', 400, 'The body must be valid JSON with unique keys and exact numeric values.');
        }
    }

    public static function fromCanonical(string $canonical): ProvisionAccountCommand
    {
        return ProvisionAccountCommand::fromCanonical($canonical, static fn (array $projection): string =>
            self::digest(self::canonical(json_encode($projection, JSON_THROW_ON_ERROR))));
    }

    public static function digest(string $canonical): string
    {
        return JcsDigest::ofCanonical($canonical)->value;
    }

    public static function key(string $directory, string $id): string
    {
        return (new FileSecrets($directory))->key('provisioning.json', 32, $id)['key'];
    }
}
