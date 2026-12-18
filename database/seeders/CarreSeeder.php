<?php

namespace Database\Seeders;

use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Complète chaque quartier déjà présent en base jusqu'à 20 carrés (« Carré 1 » … « Carré 20 »).
 *
 * Les quartiers sont lus en base, jamais créés ici. Le seeder peut être relancé sans risque :
 * il ne modifie ni ne supprime aucun carré, et ne recrée pas un carré supprimé au back-office.
 */
class CarreSeeder extends Seeder
{
    public const CARRES_PAR_QUARTIER = 20;

    public function run(): void
    {
        $quartiers = Quartier::orderBy('ordre_affichage')->orderBy('nom')->get();

        if ($quartiers->isEmpty()) {
            $this->command?->warn('CarreSeeder : aucun quartier en base, aucun carré créé.');

            return;
        }

        $crees = DB::transaction(fn () => $quartiers->sum(fn (Quartier $quartier) => $this->completer($quartier)));

        $this->command?->info("CarreSeeder : {$crees} carré(s) créé(s) pour {$quartiers->count()} quartier(s).");
    }

    private function completer(Quartier $quartier): int
    {
        $existants = Carre::withTrashed()->where('quartier_id', $quartier->id)->get();
        $manquants = self::CARRES_PAR_QUARTIER - $existants->reject->trashed()->count();
        $numerosPris = $existants->map(fn (Carre $carre) => $this->numero($carre->nom))->filter()->all();

        $crees = 0;
        for ($numero = 1; $numero <= self::CARRES_PAR_QUARTIER && $crees < $manquants; $numero++) {
            if (in_array($numero, $numerosPris, true)) {
                continue;
            }

            // Code laissé vide : il est facultatif, unique pour toute la commune, et c'est à elle de l'attribuer.
            Carre::create([
                'quartier_id' => $quartier->id,
                'nom' => "Carré {$numero}",
                'ordre_affichage' => $numero,
                'is_active' => true,
            ]);
            $crees++;
        }

        return $crees;
    }

    /** Numéro porté par un nom saisi à la main : « Carré 3 », « carre 03 », « Carré n° 3 ». */
    private function numero(?string $nom): ?int
    {
        return preg_match('/^\s*carr[ée]\s*(?:n\s*°\s*)?0*(\d+)\s*$/iu', (string) $nom, $m) ? (int) $m[1] : null;
    }
}
