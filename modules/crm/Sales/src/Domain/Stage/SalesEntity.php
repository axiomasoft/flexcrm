<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Stage;

enum SalesEntity: string
{
    case Request = 'request';
    case Lead = 'lead';
    case Deal = 'deal';

    public function table(): string
    {
        return 'crm.crm_'.$this->value.'s';
    }

    public function initialState(): string
    {
        return $this === self::Request ? 'new' : 'open';
    }

    /** @return array<string, list<string>> */
    public function transitions(): array
    {
        return ['initial' => [$this->initialState()]] + match ($this) {
            self::Request => [
                'new' => ['new', 'triage', 'qualified', 'rejected', 'spam', 'converted'],
                'triage' => ['triage', 'qualified', 'rejected', 'spam', 'converted'],
                'qualified' => ['qualified', 'triage', 'rejected', 'spam', 'converted'],
                'converted' => [], 'rejected' => [], 'spam' => [],
            ],
            self::Lead => ['open' => ['open', 'junk', 'converted'], 'converted' => [], 'junk' => []],
            self::Deal => ['open' => ['open', 'won', 'lost'], 'won' => ['open'], 'lost' => ['open']],
        };
    }
}
