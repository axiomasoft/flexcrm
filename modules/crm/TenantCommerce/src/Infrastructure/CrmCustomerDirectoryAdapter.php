<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Infrastructure;

use Commerz\Identity\CustomerRef;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Customers\Data\CustomerProfile;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Crm\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Crm\Contracts\RecordType;
use Illuminate\Support\Str;

final readonly class CrmCustomerDirectoryAdapter implements CustomerDirectory
{
    public function __construct(private ScopedDatabasePort $database, private CrmRecordRepository $records) {}

    public function find(CustomerRef $customer): ?CustomerProfile
    {
        if ($customer->type !== 'crm_contact' || !Str::isUuid($customer->id) || !$this->database->isActive()) {
            return null;
        }
        $record = $this->records->find(RecordType::Contact, $customer->id);
        if ($record === null || $record['company_id'] !== $this->database->scope()->scopeId) {
            return null;
        }

        return new CustomerProfile($customer);
    }
}
