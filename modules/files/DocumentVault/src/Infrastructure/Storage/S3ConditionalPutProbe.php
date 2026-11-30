<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use RuntimeException;

final readonly class S3ConditionalPutProbe
{
    public function __construct(private S3ClientInterface $client, private string $bucket, private string $prefix = '') {}

    public function verify(): void
    {
        $target = ['Bucket' => $this->bucket, 'Key' => $this->prefix.'_vaulter_probes/'.bin2hex(random_bytes(16))];
        $options = ['@http' => ['timeout' => 5, 'connect_timeout' => 2], '@retries' => 0];
        $conditional = $target + $options + ['IfNoneMatch' => '*'];
        $first = $this->client->putObject($conditional + ['Body' => 'vaulter-conditional-put-first']);
        $cleanup = $target + $options;
        $version = $first->get('VersionId');
        if (is_string($version) && $version !== '' && $version !== 'null') {
            $cleanup['VersionId'] = $version;
        }

        try {
            try {
                $second = $this->client->putObject($conditional + ['Body' => 'vaulter-conditional-put-second']);
            } catch (AwsException $error) {
                if ($error->getStatusCode() === 412) {
                    return;
                }
                throw new RuntimeException('Vault S3 returned an unexpected conditional PUT result.', previous: $error);
            }

            $secondVersion = $second->get('VersionId');
            if (is_string($secondVersion) && $secondVersion !== '' && $secondVersion !== $version && $secondVersion !== 'null') {
                $this->client->deleteObject(['VersionId' => $secondVersion] + $target + $options);
            }

            throw new RuntimeException('Vault S3 accepted a second conditional PUT.');
        } finally {
            $this->client->deleteObject($cleanup);
        }
    }
}
