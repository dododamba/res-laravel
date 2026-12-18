<?php

namespace Tests\Feature\Database;

use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use Database\Seeders\CarreSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CarreSeederTest extends TestCase
{
    use RefreshDatabase;

    private function quartier(string $nom): Quartier
    {
        return Quartier::create(['nom' => $nom]);
    }

    public function test_chaque_quartier_existant_recoit_vingt_carres_numerotes(): void
    {
        $a = $this->quartier('TEST_Quartier A');
        $b = $this->quartier('TEST_Quartier B');

        $this->seed(DatabaseSeeder::class);

        $attendus = array_map(fn (int $n) => "Carré {$n}", range(1, 20));
        $this->assertSame($attendus, $a->carres()->pluck('nom')->all());
        $this->assertSame($attendus, $b->carres()->pluck('nom')->all());
        $this->assertSame(40, Carre::active()->count());
        $this->assertSame(2, Quartier::count());
    }

    public function test_relancer_le_seeder_ne_cree_aucun_doublon(): void
    {
        $this->quartier('TEST_Quartier A');

        $this->seed(CarreSeeder::class);
        $ids = Carre::orderBy('id')->pluck('id')->all();
        $this->seed(CarreSeeder::class);

        $this->assertSame($ids, Carre::orderBy('id')->pluck('id')->all());
    }

    public function test_les_carres_deja_saisis_sont_conserves_et_completes_a_vingt(): void
    {
        $quartier = $this->quartier('TEST_Quartier A');
        $numerote = $quartier->carres()->create(['nom' => 'carre 03', 'code' => 'TEST_C3']);
        $nomme = $quartier->carres()->create(['nom' => 'TEST_Carré du marché']);

        $this->seed(CarreSeeder::class);

        $this->assertSame(20, $quartier->carres()->count());
        $this->assertSame('carre 03', $numerote->fresh()->nom);
        $this->assertSame('TEST_C3', $numerote->fresh()->code);
        $this->assertNotNull($nomme->fresh());
        $this->assertFalse($quartier->carres()->where('nom', 'Carré 3')->exists());
    }

    public function test_un_carre_supprime_au_back_office_n_est_pas_recree(): void
    {
        $quartier = $this->quartier('TEST_Quartier A');
        $this->seed(CarreSeeder::class);
        $quartier->carres()->where('nom', 'Carré 5')->firstOrFail()->delete();

        $this->seed(CarreSeeder::class);

        $this->assertSame(19, $quartier->carres()->count());
    }

    public function test_sans_quartier_aucun_carre_n_est_cree(): void
    {
        $this->seed(CarreSeeder::class);

        $this->assertSame(0, Carre::count());
    }
}
