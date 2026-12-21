<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedPost;

interface FeedPublication
{
    /** @param array<string,mixed>|null $document */
    public function add(FeedContext $access, FeedPost $post, string $driver, string $externalId, ?array $document): void;

    /** @param list<array{subject_company_id:string,subject_type:string,subject_id:string}> $subjects */
    public function addSubjects(FeedContext $access, FeedPost $post, array $subjects): void;

    public function enrollTargets(string $postId): void;

    /** @param list<string> $ids
     * @return array<string,array<string,mixed>> */
    public function readMany(array $ids): array;
}
