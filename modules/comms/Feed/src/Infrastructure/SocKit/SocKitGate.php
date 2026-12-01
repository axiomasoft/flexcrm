<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use Composer\InstalledVersions;
use Illuminate\Contracts\Config\Repository;
use ReflectionMethod;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Posts\Posts;
use SocKit\Schema\Internal\ReadinessCatalog;

final readonly class SocKitGate
{
    public function __construct(private Repository $config) {}

    /** @return array{driver:string,rls_mode:string,gates:array<string,array{passed:bool,reason:string}>} */
    public function inspect(): array
    {
        $mode = $this->config->get('sockit.storage.rls_mode');
        $pins = true;
        foreach (['axiomasoft/sockit', 'axiomasoft/sockit-groups', 'axiomasoft/sockit-posts', 'axiomasoft/sockit-reactions'] as $package) {
            $pins = $pins && InstalledVersions::isInstalled($package)
                && InstalledVersions::getVersion($package) === '0.1.0.0';
        }
        $hooks = $pins && method_exists(Posts::class, 'readMany') && method_exists(Posts::class, 'erase')
            && interface_exists(OutboxResourceGuard::class);
        $readiness = $mode === 'enforced' && method_exists(ReadinessCatalog::class, 'inspect')
            && in_array('rlsMode', array_map(static fn (\ReflectionParameter $p): string => $p->getName(),
                (new ReflectionMethod(ReadinessCatalog::class, 'inspect'))->getParameters()), true);
        $noVendorMigrations = $this->config->get('packman.schema.auto_load_migrations') === false;

        return [
            'driver' => 'chatom_feed',
            'rls_mode' => $mode === 'enforced' ? $mode : 'unverified',
            'gates' => [
                'G1' => $this->result(false, $hooks ? 'required APIs found, historical erasure and resource guard require live proof'
                    : 'required SocKit release or API unavailable'),
                'G2' => $this->result(false, $readiness ? 'enforced readiness capability present, live RLS proof required'
                    : 'enforced readiness capability unavailable'),
                'G3' => $this->result(false, $noVendorMigrations ? 'vendor migration discovery disabled, live catalog proof required'
                    : 'vendor migration discovery enabled'),
                'G4' => $this->result(false, 'SocKit tenant SPI and worker relay qualification required'),
                'G5' => $this->result(false, 'the installed Posts command owns its transaction, so atomic host publication is unverified'),
                'G6' => $this->result(false, 'live sockit:doctor, negative read and batch p95 evidence required'),
            ],
        ];
    }

    /** @return array{passed:bool,reason:string} */
    private function result(bool $passed, string $reason): array
    {
        return ['passed' => $passed, 'reason' => $reason];
    }
}
