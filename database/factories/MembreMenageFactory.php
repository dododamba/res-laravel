<?php

namespace Database\Factories;

use App\Models\MembreMenage;
use App\Models\Recensement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * [DB-005] Membres de ménage de TEST (préfixe TEST_), rattachés à un ménage TEST_ créé à la volée.
 *
 * @extends Factory<MembreMenage>
 */
class MembreMenageFactory extends Factory
{
    protected $model = MembreMenage::class;

    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(),
            'recensement_id' => function () {
                $id = (string) Str::uuid();
                $rec = new Recensement;
                $rec->forceFill(['id' => $id, 'uuid' => $id, 'nom_recensement' => 'TEST_Menage_'.Str::random(6)])->save();

                return $id;
            },
            'nom' => 'TEST_Nom_'.Str::random(5),
            'prenom' => 'TEST_Prenom',
            'sexe' => fake()->randomElement(['M', 'F']),
            'age' => fake()->numberBetween(0, 90),
            'lien' => 'Enfant',
            'niveau_scolaire' => 'Primaire',
        ];
    }

    public function chef(): static
    {
        return $this->state(fn () => ['lien' => MembreMenage::LIEN_CHEF, 'age' => fake()->numberBetween(18, 90)]);
    }
}
