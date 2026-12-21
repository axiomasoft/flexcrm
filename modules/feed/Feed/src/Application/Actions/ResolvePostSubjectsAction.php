<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexCrm\Modules\Feed\Application\Dtos\ResolvePostSubjectsInput;
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\ResolvePostSubjectsRepository;
use FlexCrm\Modules\Feed\Infrastructure\Wire\{ReadSubjectVisibilityClient, ResolveFilesPointerClient};

/**
 * Resolves typed subject links for feed posts.
 *
 * Reads subject pointers inside a short DB transaction (protected by RLS),
 * then performs remote owner visibility checks strictly outside any DB transaction.
 * Only subjects allowed for both the post and the target owner are disclosed.
 */
final readonly class ResolvePostSubjectsAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private ResolvePostSubjectsRepository $repository,
        private FeedEntitlements $entitlements,
        private ReadSubjectVisibilityClient $crmVisibility,
        private ResolveFilesPointerClient $filesPointer,
    ) {}

    /**
     * @return array<string,list<array{subject_type:string,subject_id:string,subject_company_id:string,ordinal:int,route:string,revision_id?:?string}>>
     */
    public function handle(FeedAccess $access, ResolvePostSubjectsInput $input): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');

        // Step 1: Read visible post_subjects under RLS.
        $byPost = $this->transaction->run(
            $access->scope,
            fn (): array => $this->repository->findForPosts($input->postIds),
        );

        $crmSubjects = [];
        $fileSubjects = [];
        foreach ($byPost as $subjects) {
            foreach ($subjects as $subject) {
                if (in_array($subject['subject_type'], ['task', 'event', 'deal'], true)) {
                    $crmSubjects[] = $subject;
                } elseif (in_array($subject['subject_type'], ['file', 'document', 'canvas'], true)) {
                    $fileSubjects[] = $subject;
                }
            }
        }

        // Step 2: Remote owner visibility checks outside any DB transaction.
        $crmResults = $crmSubjects !== [] ? $this->crmVisibility->checkBatch($access, $crmSubjects) : [];
        $fileResults = [];
        foreach ($fileSubjects as $subject) {
            $key = $subject['subject_type'].':'.$subject['subject_id'];
            if (!isset($fileResults[$key])) {
                if ($subject['subject_company_id'] !== $access->scope->scopeId) {
                    $fileResults[$key] = ['allowed' => false, 'node_id' => $subject['subject_id'], 'revision_id' => null, 'route' => null];
                } else {
                    $fileResults[$key] = $this->filesPointer->resolve($access, $subject['subject_id']);
                }
            }
        }

        // Step 3: Project only allowed subjects without leaking private properties.
        $resolved = [];
        foreach ($input->postIds as $postId) {
            $resolved[$postId] = [];
            foreach ($byPost[$postId] ?? [] as $subject) {
                $key = $subject['subject_type'].':'.$subject['subject_id'];
                if (in_array($subject['subject_type'], ['task', 'event', 'deal'], true)) {
                    $check = $crmResults[$key] ?? null;
                    if ($check !== null && $check['allowed'] && $check['route'] !== null) {
                        $resolved[$postId][] = [
                            'subject_type' => $subject['subject_type'],
                            'subject_id' => $subject['subject_id'],
                            'subject_company_id' => $subject['subject_company_id'],
                            'ordinal' => $subject['ordinal'],
                            'route' => $check['route'],
                        ];
                    }
                } elseif (in_array($subject['subject_type'], ['file', 'document', 'canvas'], true)) {
                    $check = $fileResults[$key] ?? null;
                    if ($check !== null && $check['allowed'] && $check['route'] !== null) {
                        $resolved[$postId][] = [
                            'subject_type' => $subject['subject_type'],
                            'subject_id' => $subject['subject_id'],
                            'subject_company_id' => $subject['subject_company_id'],
                            'ordinal' => $subject['ordinal'],
                            'route' => $check['route'],
                            'revision_id' => $check['revision_id'],
                        ];
                    }
                }
            }
        }

        return $resolved;
    }
}
