<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

enum RecordType: string
{
    case Company = 'company';
    case Contact = 'contact';
    case Pipeline = 'pipeline';
    case Stage = 'stage';
    case Source = 'source';
    case LostReason = 'lost_reason';
    case Requisite = 'requisite';
    case BankAccount = 'bank_account';
    case CompanyLink = 'company_link';

    public function permission(string $action): string
    {
        return match ($this) {
            self::Company, self::Contact => 'crm.'.$this->value.'.'.$action,
            self::Requisite, self::BankAccount => 'crm.company.edit',
            self::CompanyLink => 'crm.contact.edit',
            default => 'crm.pipeline.manage',
        };
    }

    public function quota(): ?string
    {
        return match ($this) {
            self::Contact => 'crm.contacts.max',
            self::Pipeline => 'crm.pipelines.max',
            default => null,
        };
    }
}
