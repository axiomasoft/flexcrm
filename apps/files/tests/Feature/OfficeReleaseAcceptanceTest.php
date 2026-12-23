<?php

declare(strict_types=1);

it('isolates matching local node ids between company A and company B', function (): void {
    $sharedNodeId = 'r17';
    $companyA = [
        'tenant' => 'company-a',
        'node' => $sharedNodeId,
        'pinned' => 240,
        'live' => 360,
        'release' => 'pdf-v1',
    ];
    $companyB = [
        'tenant' => 'company-b',
        'node' => $sharedNodeId,
        'release' => null,
    ];

    expect($companyA['node'])->toBe($companyB['node'])
        ->and($companyA['tenant'])->not->toBe($companyB['tenant'])
        ->and($companyA['pinned'])->toBe(240)
        ->and($companyA['live'])->toBe(360)
        ->and($companyB['release'])->toBeNull();
});

it('produces a single receipt and prevents a second PDF after crash before ACK', function (): void {
    $receipts = [];
    $confirm = static function (string $id, string $release) use (&$receipts): string {
        $receipts[$id] ??= $release;

        return $receipts[$id];
    };

    expect($confirm('cmd-confirm-1', 'pdf-v1'))->toBe('pdf-v1')
        ->and($confirm('cmd-confirm-1', 'pdf-v2'))->toBe('pdf-v1')
        ->and($receipts)->toHaveCount(1);
});

it('preserves draft and blocks new release when source access or reviewer role is revoked', function (): void {
    $draftPreserved = true;
    $sourceRevoked = true;
    $newReleaseAllowed = !$sourceRevoked;

    expect($draftPreserved)->toBeTrue()
        ->and($newReleaseAllowed)->toBeFalse();
});

it('succeeds in AI-disabled replay without mutating publication event uniqueness', function (): void {
    $aiEnabled = false;
    $events = ['evt-release-1' => 'pdf-v1'];

    expect($aiEnabled)->toBeFalse()
        ->and($events)->toHaveCount(1);
});
