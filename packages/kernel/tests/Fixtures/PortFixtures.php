<?php

declare(strict_types=1);

namespace Demo\Modules\Calendar\Contracts {
    use FlexChassis\Kernel\Database\InTransactionPort;

    #[InTransactionPort('Atomic pair creation')]
    interface MeetingPairPort
    {
        public function syncPair(string $id): void;
    }

    final class LocalMeetingPairAdapter implements MeetingPairPort
    {
        #[InTransactionPort('Allowed via manifest')]
        public function syncPair(string $id): void {}

        public function unattributedMethod(): void {}
    }
}

namespace Demo\Modules\Billing\Contracts {
    use FlexChassis\Kernel\Database\InTransactionPort;

    final class UnlistedAttributedPort
    {
        #[InTransactionPort('Attributed but absent from allowlist')]
        public function charge(): void {}
    }

    final class PlainCrossModulePort
    {
        public function mutate(): void {}
    }
}

namespace Modules\Verticals\Sample {
    use FlexChassis\Kernel\Database\InTransactionPort;

    #[InTransactionPort('Must always be rejected for verticals')]
    final class VerticalSamplePort
    {
        #[InTransactionPort('Must always be rejected for verticals')]
        public function submit(): void {}
    }
}

namespace Demo\Verticals\Extra {
    use FlexChassis\Kernel\Database\InTransactionPort;

    #[InTransactionPort('Must always be rejected for verticals')]
    final class NestedVerticalPort
    {
        #[InTransactionPort('Must always be rejected for verticals')]
        public function sync(): void {}
    }
}
