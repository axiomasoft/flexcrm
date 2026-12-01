<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

use RuntimeException;

final class UnsafeDocx extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The DOCX archive failed validation.');
    }
}
