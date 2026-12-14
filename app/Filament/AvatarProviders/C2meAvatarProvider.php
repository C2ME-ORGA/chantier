<?php

namespace App\Filament\AvatarProviders;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class C2meAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $name = trim((string) $record->getAttribute('name'));

        $initials = Str::of($name)
            ->explode(' ')
            ->map(static function (string $segment): string {
                $letters = preg_replace('/^[^\p{L}\p{N}]+/u', '', $segment) ?? '';

                return mb_strtoupper(mb_substr($letters, 0, 1));
            })
            ->filter()
            ->take(2)
            ->implode('');

        if ($initials === '') {
            $initials = '?';
        }

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="32" fill="#2C617B"/><text x="32" y="41" text-anchor="middle" font-family="Inter, Arial, sans-serif" font-size="25" font-weight="600" fill="#F1F7FA">%s</text></svg>',
            e($initials),
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
