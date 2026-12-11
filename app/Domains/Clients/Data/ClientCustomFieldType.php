<?php

namespace App\Domains\Clients\Data;

/**
 * Type of a configurable client custom field.
 */
enum ClientCustomFieldType: string
{
    case Text = 'text';
    case LongText = 'long_text';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Date = 'date';
    case Boolean = 'boolean';
    case Select = 'select';
    case Url = 'url';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Texte court',
            self::LongText => 'Texte long',
            self::Integer => 'Entier',
            self::Decimal => 'Décimal',
            self::Date => 'Date',
            self::Boolean => 'Booléen',
            self::Select => 'Liste de choix',
            self::Url => 'URL',
        };
    }

    public function valueColumn(): string
    {
        return match ($this) {
            self::Text, self::LongText, self::Select, self::Url => 'value_text',
            self::Integer => 'value_integer',
            self::Decimal => 'value_decimal',
            self::Date => 'value_date',
            self::Boolean => 'value_boolean',
        };
    }
}
