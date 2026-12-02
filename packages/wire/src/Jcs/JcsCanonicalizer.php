<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Jcs;

use FlexChassis\Kernel\Json\JcsCanonicalizer as KernelJcsCanonicalizer;

class_exists(DuplicateJsonKeyException::class);
class_exists(JsonObject::class);
class_exists(StreamingJsonLexer::class);
class_exists(JcsDigest::class);

if (!class_exists(JcsCanonicalizer::class, false)) {
    class_alias(KernelJcsCanonicalizer::class, JcsCanonicalizer::class);
}
