<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Jcs;

use FlexChassis\Kernel\Json\StreamingJsonLexer as KernelStreamingJsonLexer;

class_exists(DuplicateJsonKeyException::class);
class_exists(JsonObject::class);

if (!class_exists(StreamingJsonLexer::class, false)) {
    class_alias(KernelStreamingJsonLexer::class, StreamingJsonLexer::class);
}
