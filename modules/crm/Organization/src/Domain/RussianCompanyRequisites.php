<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;


use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
final readonly class RussianCompanyRequisites
{
    public function __construct(
        public ?string $inn,
        public ?string $kpp,
        public ?string $ogrn,
    ) {
        if ($this->inn !== null && preg_match('/\A(?:\d{10}|\d{12})\z/', $this->inn) !== 1) {
            throw OrganizationProblems::validationFailed('INN must contain 10 or 12 digits.');
        }

        if ($this->kpp !== null && preg_match('/\A[0-9]{4}[0-9A-Z]{2}[0-9]{3}\z/', $this->kpp) !== 1) {
            throw OrganizationProblems::validationFailed('KPP must match 9-character RF format.');
        }

        if ($this->ogrn !== null && preg_match('/\A(?:\d{13}|\d{15})\z/', $this->ogrn) !== 1) {
            throw OrganizationProblems::validationFailed('OGRN/OGRNIP must contain 13 or 15 digits.');
        }
    }
}
