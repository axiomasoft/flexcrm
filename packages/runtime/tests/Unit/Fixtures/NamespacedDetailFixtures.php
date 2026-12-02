<?php

declare(strict_types=1);

namespace One {
    final readonly class Detail
    {
        public function __construct(
            public string $oneField,
        ) {}
    }
}

namespace Two {
    final readonly class Detail
    {
        public function __construct(
            public int $twoField,
        ) {}
    }
}

namespace {
    final readonly class Two_Detail
    {
        public function __construct(
            public bool $flatField,
        ) {}
    }
}
