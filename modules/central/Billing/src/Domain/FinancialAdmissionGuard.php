<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain;

use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use DateTimeImmutable;
use DateTimeZone;

final class FinancialAdmissionGuard
{
    private const array REFERENCES = ['installationRef', 'ownerSessionRef', 'processRef', 'nonce'];
    private const array GENERATIONS = ['deploymentGeneration', 'attachmentGeneration', 'authorityEpoch'];

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $anchor
     * @return array{installationRef: string, ownerSessionRef: string, deploymentGeneration: int,
     *     attachmentGeneration: int, authorityEpoch: int, permittedModes: list<string>,
     *     processRef: string, expiresAt: DateTimeImmutable, nonce: string}
     */
    public function verify(
        array $claims,
        array $anchor,
        BillingScope $scope,
        string $mode,
        string $processRef,
        DateTimeImmutable $now,
    ): array {
        $fields = [...self::REFERENCES, ...self::GENERATIONS, 'permittedModes', 'expiresAt'];
        if (count($claims) !== count($fields) || array_diff($fields, array_keys($claims)) !== []) {
            throw BillingProblems::admissionDenied('Financial admission fields are invalid.');
        }
        foreach (self::REFERENCES as $key) {
            $ref = $claims[$key];
            if (!is_string($ref) || trim($ref) === '' || strlen($ref) > 200 || str_contains($ref, "\0")) {
                throw BillingProblems::admissionDenied('Financial admission reference is invalid.');
            }
        }
        foreach (self::GENERATIONS as $key) {
            if (!is_int($claims[$key]) || $claims[$key] < 1 || $claims[$key] !== ($anchor[$key] ?? null)) {
                throw BillingProblems::admissionDenied('Financial admission generation differs from the adopted session.');
            }
        }
        $modes = $claims['permittedModes'];
        if (!is_array($modes) || !array_is_list($modes) || count($modes) < 1 || count($modes) > 2) {
            throw BillingProblems::admissionDenied('Financial admission modes are invalid.');
        }
        foreach ($modes as $permitted) {
            if (!in_array($permitted, ['active', 'recovery'], true)) {
                throw BillingProblems::admissionDenied('Financial admission mode is invalid.');
            }
        }
        if (count(array_unique($modes)) !== count($modes)
            || !in_array($mode, $modes, true) || $mode !== ($anchor['state'] ?? null)
            || $scope->installationRef !== $claims['installationRef']
            || $claims['installationRef'] !== ($anchor['installationRef'] ?? null)
            || $claims['ownerSessionRef'] !== ($anchor['ownerSessionRef'] ?? null)
            || $claims['processRef'] !== $processRef) {
            throw BillingProblems::admissionDenied('Financial admission does not match the current process and session.');
        }
        $expiresAt = $this->parseExpiry($claims['expiresAt']);
        if ($expiresAt <= $now || $expiresAt > $now->setTimezone(new DateTimeZone('UTC'))->modify('+300 seconds')) {
            throw BillingProblems::admissionDenied('Financial admission expiry must be in the next 300 seconds.');
        }

        return array_replace($claims, ['expiresAt' => $expiresAt]);
    }

    private function parseExpiry(mixed $value): DateTimeImmutable
    {
        if (is_int($value) && $value > 0) {
            return new DateTimeImmutable('@'.$value);
        }
        if (is_string($value)
            && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value) === 1) {
            $expiry = DateTimeImmutable::createFromFormat(
                str_contains($value, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP',
                $value,
            );
            if ($expiry !== false && DateTimeImmutable::getLastErrors() === false) {
                return $expiry;
            }
        }
        throw BillingProblems::admissionDenied('Financial admission expiry is invalid.');
    }
}
