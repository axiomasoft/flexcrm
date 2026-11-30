<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Tenancy;

use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\QueueBoundaryFactory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Selection;

require_once __DIR__.'/SafeTenantRuntimeL1L2Test.php';

final class QueueAndStreamBoundaryTest extends RuntimeTestCase
{
    public function testStreamAndDownloadSendWithTheTenantContextAndRestoreIt(): void
    {
        $pdo = $this->markerPdo();
        $app = $this->bootRuntime(static fn () => $pdo);
        $runtime = $app->make(TenantRuntime::class);
        $app['router']->get('/_stream_probe', static fn () => new StreamedResponse(static function () use ($runtime): void {
            self::assertSame(self::ACCOUNT, $runtime->current()->context->identity->id);
            echo 'streamed';
        }));

        $file = tempnam(sys_get_temp_dir(), 'tenant-download-');
        file_put_contents($file, 'downloaded');
        try {
            $app['router']->get('/_download_probe', static fn () => new class($file, $runtime, self::ACCOUNT) extends BinaryFileResponse {
                public function __construct(string $file, private readonly TenantRuntime $runtime, private readonly string $account)
                {
                    parent::__construct($file);
                }

                public function sendContent(): static
                {
                    if ($this->runtime->current()->context->identity->id !== $this->account) {
                        throw new \LogicException('Download outside the admitted tenant.');
                    }

                    return parent::sendContent();
                }
            });
            foreach (['/_stream_probe' => 'streamed', '/_download_probe' => 'downloaded'] as $path => $content) {
                $request = Request::create($path);
                $request->attributes->set(Selection::class, $this->selection());
                $kernel = $app->make(Kernel::class);
                $response = $kernel->handle($request);
                ob_start();
                try {
                    $response->send(false);
                    self::assertSame($content, ob_get_contents());
                } finally {
                    ob_end_clean();
                }
                $kernel->terminate($request, $response);
                self::assertSame('missing', $runtime->current()->kind);
                self::assertFalse($app->bound(OrgScopeFacility::ACTIVE));
            }
        } finally {
            unlink($file);
        }
    }

    public function testJobResetsConnectionsBeforeResolvingTenantOrHydrating(): void
    {
        $pdo = $this->markerPdo(role: 'crm_core_worker');
        $app = $this->bootRuntime(static fn () => $pdo, 'crm_core_worker');
        $runtime = $app->make(TenantRuntime::class);

        $previous = 'previous job session value';
        $resets = [];
        $raw = $this->createStub(PDO::class);
        $raw->method('exec')->willReturnCallback(static function (string $sql) use (&$resets, &$previous): int {
            $resets[] = $sql;
            if ($sql === 'RESET ALL') {
                $previous = '';
            }

            return 0;
        });
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn(['tenant' => new PostgresConnection($raw, 'acc_fixture', '', ['driver' => 'pgsql'])]);
        $hygiene = new ConnectionHygiene($db);
        [$registry, $directory] = $this->signedRegistry($hygiene);

        try {
            $selection = $this->selection();
            $app->instance(QueueRegistry::class, $registry);
            $app->make(QueueBoundaryFactory::class)->register('tenant.probe',
                static function () use ($selection, &$previous, &$resets): Selection {
                    self::assertSame('', $previous);
                    self::assertContains('SELECT pg_catalog.pg_advisory_unlock_all()', $resets);

                    return $selection;
                },
                static function () use ($runtime): string {
                    self::assertSame(self::ACCOUNT, $runtime->current()->context->identity->id);

                    return 'handled';
                });
            $envelope = $registry->seal('tenant.probe', ['recovery_generation' => self::GENERATION]);
            self::assertSame('handled', new QueueContextBoundary($registry, $hygiene)->run($envelope));
            self::assertSame(2, count(array_keys($resets, 'RESET ALL', true)));
            self::assertSame('missing', $runtime->current()->kind);
        } finally {
            $this->removeKeys($directory);
        }
    }

    public static function invalidJobs(): iterable
    {
        yield 'serialized Eloquent' => ['serialized'];
        yield 'too many keys' => ['keys'];
        yield 'bad HMAC' => ['tampered'];
        yield 'float before coercion' => ['float'];
    }

    #[DataProvider('invalidJobs')]
    public function testScalarSignedBoundaryRejectsUnsafeJobs(string $kind): void
    {
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($db);
        [$registry, $directory] = $this->signedRegistry($hygiene);
        $registry->register('probe', static fn () => self::fail('The invalid job was hydrated.'));
        try {
            $this->expectException(InvalidArgumentException::class);
            match ($kind) {
                'serialized' => $registry->seal('probe', ['model' => 'O:38:"'.Model::class.'":0:{}']),
                'keys' => $registry->seal('probe', array_combine(array_map(static fn (int $key): string => 'key'.$key, range(1, 65)), range(1, 65))),
                'float' => $registry->seal('probe', ['credits' => 1.0]),
                'tampered' => new QueueContextBoundary($registry, $hygiene)->run(
                    str_replace('untampered', 'modified', $registry->seal('probe', ['value' => 'untampered'])),
                ),
            };
        } finally {
            $this->removeKeys($directory);
        }
    }
}
