<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

/**
 * Reads typed subject references from feed.post_subjects under RLS.
 */
final readonly class ResolvePostSubjectsRepository
{
    public function __construct(private FeedDatabase $database) {}

    /**
     * @param list<string> $postIds
     * @return array<string,list<array{id:string,post_id:string,company_id:?string,subject_company_id:string,subject_type:string,subject_id:string,ordinal:int}>>
     */
    public function findForPosts(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        $rows = $this->database->connection()->table('feed.post_subjects')
            ->select(['id', 'post_id', 'company_id', 'subject_company_id', 'subject_type', 'subject_id', 'ordinal'])
            ->whereIn('post_id', $postIds)
            ->orderBy('post_id')
            ->orderBy('ordinal')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $postId = (string) $row->post_id;
            $grouped[$postId][] = [
                'id' => (string) $row->id,
                'post_id' => $postId,
                'company_id' => $row->company_id !== null ? (string) $row->company_id : null,
                'subject_company_id' => (string) $row->subject_company_id,
                'subject_type' => (string) $row->subject_type,
                'subject_id' => (string) $row->subject_id,
                'ordinal' => (int) $row->ordinal,
            ];
        }

        return $grouped;
    }
}
