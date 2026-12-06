<?php

namespace App\Domains\Clients\Data;

final readonly class ClientComparisonContact
{
    /**
     * @param  list<ClientComparisonContactMethod>  $methods
     */
    public function __construct(
        public int $contactId,
        public ?string $firstName,
        public ?string $lastName,
        public string $normalizedFullName,
        public ?string $ownerType,
        public ?int $ownerId,
        public array $methods,
    ) {}

    /**
     * @return list<string>
     */
    public function emails(): array
    {
        return $this->normalizedValuesForChannel('email');
    }

    /**
     * @return list<string>
     */
    public function phones(): array
    {
        return $this->normalizedValuesForChannel('phone');
    }

    /**
     * @return list<string>
     */
    private function normalizedValuesForChannel(string $channel): array
    {
        $values = [];

        foreach ($this->methods as $method) {
            if ($method->channel === $channel && $method->normalizedValue !== null) {
                $values[] = $method->normalizedValue;
            }
        }

        return array_values(array_unique($values));
    }
}
