<?php

namespace App\Domains\Clients\Models\Concerns;

trait GuardsClientMutation
{
    public function save(array $options = [])
    {
        $this->assertClientMutationIsAllowed();

        return parent::save($options);
    }

    abstract protected function assertClientMutationIsAllowed(): void;
}
