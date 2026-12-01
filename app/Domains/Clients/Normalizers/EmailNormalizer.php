<?php

namespace App\\Domains\\Clients\\Normalizers;

final class EmailNormalizer
{
    public function normalize(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
