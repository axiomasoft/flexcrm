<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJson;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class SheetCommandInput
{
    /** @param array{global:int,drive:int,node:int,subject:int} $permissions */
    public function __construct(
        public SheetCommandSpec $command,
        public array $permissions,
        public bool $detachFormatting,
        public string $inputHash,
        public string $confirmationHash,
    ) {}

    public static function parse(
        string $raw,
        ?string $ifMatch,
        CanonicalJson $jcs,
        SheetCommandParser $parser,
    ): self {
        if (strlen($raw) > 1_048_576) {
            throw SpreadsheetsProblems::fromCode('limit_exceeded', 413);
        }
        try {
            $body = json_decode($jcs->canonicalize($raw), flags: JSON_THROW_ON_ERROR);
            if (!$body instanceof stdClass || !($body->pv ?? null) instanceof stdClass || count(get_object_vars($body->pv)) !== 4
                || array_diff(array_keys(get_object_vars($body)), ['command_id', 'policy', 'expected_generation', 'commands', 'pv']) !== []) {
                throw SpreadsheetsProblems::fromCode('invalid_command', 422);
            }

            $permissions = [];
            foreach (['global', 'drive', 'node', 'subject'] as $name) {
                $counter = $body->pv->{$name} ?? null;
                if (!is_int($counter) || $counter < 0 || $counter > 9_007_199_254_740_991) {
                    throw SpreadsheetsProblems::fromCode('invalid_command', 422);
                }
                $permissions[$name] = $counter;
            }

            $hash = hash('sha256', $jcs->canonicalize(json_encode(
                ['body' => $body, 'if_match' => $ifMatch], JSON_THROW_ON_ERROR,
            )));
            $detach = ($body->policy ?? null) === 'detach_conflicting_cf';
            if ($detach) {
                $body->policy = 'exact_base';
            }

            $confirmationHash = $detach
                ? hash('sha256', $jcs->canonicalize(json_encode(['body' => $body, 'if_match' => $ifMatch], JSON_THROW_ON_ERROR)))
                : $hash;

            return new self($parser->parse($body, $ifMatch), $permissions, $detach, $hash, $confirmationHash);
        } catch (JsonException|InvalidArgumentException) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
    }
}
