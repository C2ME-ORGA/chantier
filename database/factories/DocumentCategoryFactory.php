<?php

namespace Database\Factories;

use App\Domains\Documents\Models\DocumentCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DocumentCategory> */
class DocumentCategoryFactory extends Factory
{
    protected $model = DocumentCategory::class;

    public function definition(): array
    {
        $suffix = Str::lower(Str::random(8));

        return [
            'code' => 'categorie_'.$suffix,
            'name' => 'Catégorie '.$suffix,
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
