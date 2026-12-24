<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use FlexCrm\Modules\Feed\Contracts\PollDefinition;

interface Polls
{
    public function create(string $postId, ?string $companyId, PollDefinition $poll, ?string $key): void;

    /** @return array{post_id:string,author_id:string,anonymous:bool,multiple:bool,changeable:bool,open:bool,closed_at:?string,total:int,minimum:int,company_id:?string} */
    public function find(string $pollId, bool $forVote): array;

    public function matchesCloseReceipt(string $pollId, string $digest): bool;

    /** @return array{closed_at:string,transitioned:bool} */
    public function close(string $pollId, ?string $digest = null): array;

    /** @param list<string> $options */
    public function requireOptions(string $pollId, array $options): void;

    public function participate(string $pollId, string $actorId, ?string $companyId): bool;

    public function key(string $pollId): string;

    /** @param list<string> $options */
    public function replaceBallot(string $pollId, ?string $companyId, array $options, ?string $token): void;

    /** @param list<string> $options */
    public function replacePublicVote(string $pollId, ?string $companyId, array $options, string $actorId): void;

    /** @return list<array{option_id:string,label:string,votes:int}> */
    public function tally(string $pollId, bool $anonymous): array;

    public function closeDue(int $limit): int;
}
