<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Schema;

enum FieldType: string
{
    case String = 'string';
    case Text = 'text';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Money = 'money_minor';
    case Boolean = 'boolean';
    case Date = 'date';
    case Timestamp = 'timestamptz';
    case Enum = 'enum';
    case MultiEnum = 'multi_enum';
    case User = 'user_ref';
    case Department = 'dept_ref';
    case Entity = 'entity_ref';
    case File = 'file_ref';

    public function projection(): ?string
    {
        return match ($this) {
            self::Text => null,
            self::String, self::Enum, self::MultiEnum => 'text',
            self::Integer, self::Decimal, self::Money, self::Boolean => 'num',
            self::Date, self::Timestamp => 'ts',
            self::User, self::Department, self::Entity, self::File => 'uuid',
        };
    }

    public function allowsUnique(): bool
    {
        return !in_array($this, [self::Text, self::MultiEnum, self::Boolean, self::Money, self::Department, self::File], true);
    }
}
