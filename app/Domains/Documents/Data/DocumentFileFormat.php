<?php

namespace App\Domains\Documents\Data;

/**
 * Formats de fichiers documentaires autorisés.
 *
 * Le MIME retourné est le type canonique enregistré en base. Il ne provient
 * jamais du client et ne dépend pas du type MIME déclaré par le navigateur.
 */
enum DocumentFileFormat: string
{
    case Pdf = 'pdf';
    case Jpeg = 'jpg';
    case Png = 'png';
    case Docx = 'docx';
    case Xlsx = 'xlsx';

    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Jpeg => 'image/jpeg',
            self::Png => 'image/png',
            self::Docx => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }

    public function storageExtension(): string
    {
        return $this->value;
    }

    /**
     * @return list<string>
     */
    public function acceptedClientExtensions(): array
    {
        return match ($this) {
            self::Pdf => ['pdf'],
            self::Jpeg => ['jpg', 'jpeg'],
            self::Png => ['png'],
            self::Docx => ['docx'],
            self::Xlsx => ['xlsx'],
        };
    }

    public function isOoxml(): bool
    {
        return $this === self::Docx || $this === self::Xlsx;
    }

    /**
     * @return list<string>
     */
    public static function storageExtensions(): array
    {
        return array_map(
            static fn (self $format): string => $format->storageExtension(),
            self::cases(),
        );
    }

    public static function fromStorageExtension(string $extension): ?self
    {
        $extension = strtolower($extension);

        foreach (self::cases() as $format) {
            if ($format->storageExtension() === $extension) {
                return $format;
            }
        }

        return null;
    }
}
