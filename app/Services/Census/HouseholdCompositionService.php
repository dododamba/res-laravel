<?php

namespace App\Services\Census;

use App\Exceptions\DuplicateRecordException;
use App\Models\MembreMenage;
use App\Models\Recensement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * [DB-005 / DEC-014 / DEC-042] Composition d'un ménage à partir de ses membres.
 *
 * - Les compteurs `nombre_*` et `instruction_*` du ménage sont CALCULÉS PAR LE SERVEUR à partir des
 *   membres (chef compris, DEC-014), jamais repris du corps envoyé par le mobile.
 * - Un compteur dont une donnée de membre manque (sexe, âge, niveau…) vaut NULL : on ne devine pas
 *   (DEC-019). Le total `nombre_personnes` = nombre de membres.
 * - Seuils d'âge et portée des compteurs d'instruction : config/census.php (PROVISOIRES, DEC-015 / DEC-016).
 */
class HouseholdCompositionService
{
    public const COUNTERS = [
        'nombre_personnes', 'nombre_hommes', 'nombre_femmes', 'nombre_enfants', 'nombre_jeunes',
        'nombre_handicapes', 'instruction_aucun', 'instruction_primaire', 'instruction_secondaire',
        'instruction_superieur',
    ];

    private const INSTRUCTION_COUNTERS = [
        'instruction_aucun', 'instruction_primaire', 'instruction_secondaire', 'instruction_superieur',
    ];

    /**
     * Calcule les compteurs du ménage.
     *
     * @param  iterable<array<string, mixed>|MembreMenage>  $members  membres (tableaux normalisés ou modèles), chef compris
     * @param  int|null  $declaredHandicapes  nombre de personnes handicapées déclaré pour le ménage, utilisé seulement
     *                                        si l'information n'est pas connue pour chaque membre (le mobile ne la
     *                                        saisit aujourd'hui qu'au niveau du ménage)
     * @return array<string, int|null> colonne => valeur (NULL = inconnu)
     */
    public function computeCounters(iterable $members, ?int $declaredHandicapes = null): array
    {
        $members = collect($members)->values();
        $counters = array_fill_keys(self::COUNTERS, null);

        if ($members->isEmpty()) {
            $counters['nombre_handicapes'] = $declaredHandicapes;

            return $counters;
        }

        $counters['nombre_personnes'] = $members->count();

        $sexes = $members->map(fn ($m) => $this->sexe($m));
        if ($sexes->every(fn ($s) => $s !== null)) {
            $counters['nombre_hommes'] = $sexes->filter(fn ($s) => $s === 'M')->count();
            $counters['nombre_femmes'] = $sexes->filter(fn ($s) => $s === 'F')->count();
        }

        $ages = $members->map(fn ($m) => $this->age($m));
        if ($ages->every(fn ($a) => $a !== null)) {
            $enfantMax = (int) config('census.menage.enfant_age_max_exclu');
            $jeuneMin = (int) config('census.menage.jeune_age_min');
            $jeuneMax = (int) config('census.menage.jeune_age_max');
            $counters['nombre_enfants'] = $ages->filter(fn ($a) => $a < $enfantMax)->count();
            $counters['nombre_jeunes'] = $ages->filter(fn ($a) => $a >= $jeuneMin && $a <= $jeuneMax)->count();
        }

        $handicaps = $members->map(fn ($m) => $this->field($m, 'est_handicape'));
        if ($handicaps->every(fn ($h) => $h !== null)) {
            $counters['nombre_handicapes'] = $handicaps->filter(fn ($h) => (bool) $h)->count();
        } else {
            $counters['nombre_handicapes'] = $declaredHandicapes;
        }

        $instructionMembers = config('census.menage.instruction_portee') === 'tous'
            ? $members
            : $members->filter(fn ($m) => $this->isChef($m))->values();

        if ($instructionMembers->isNotEmpty()) {
            $columns = $instructionMembers->map(fn ($m) => $this->instructionColumn($m));
            if ($columns->every(fn ($c) => $c !== null)) {
                foreach (self::INSTRUCTION_COUNTERS as $column) {
                    $counters[$column] = $columns->filter(fn ($c) => $c === $column)->count();
                }
            }
        }

        return $counters;
    }

    /**
     * Enregistre les membres d'un ménage (upsert par id) et retire (suppression logique) ceux qui ne
     * figurent plus dans la liste. À appeler dans la transaction qui enregistre le ménage.
     *
     * @param  array<int, array<string, mixed>>  $members  membres normalisés (RecordCompletenessService), `id` obligatoire
     *
     * @throws DuplicateRecordException si un id de membre appartient déjà à un autre ménage
     */
    public function syncMembers(Recensement $recensement, array $members): void
    {
        DB::transaction(function () use ($recensement, $members) {
            $ids = array_values(array_filter(array_map(fn ($m) => $m['id'] ?? null, $members)));

            $foreign = MembreMenage::withTrashed()
                ->whereIn('id', $ids)
                ->where('recensement_id', '!=', $recensement->id)
                ->exists();
            if ($foreign) {
                throw new DuplicateRecordException('Un identifiant de membre est déjà utilisé par un autre ménage.');
            }

            // 1. Retrait des membres absents de la nouvelle liste (libère l'éventuel ancien chef).
            $recensement->membres()->whereNotIn('id', $ids)->get()->each->delete();

            // 2. Non-chefs d'abord, chef ensuite : un changement de chef entre deux membres existants ne
            //    doit jamais faire coexister deux chefs actifs (index unique membres_menage_un_chef_par_menage_unique).
            $ordered = collect($members)->sortBy(fn ($m) => $this->isChef($m) ? 1 : 0)->values();

            foreach ($ordered as $data) {
                $membre = MembreMenage::withTrashed()->find($data['id']) ?? new MembreMenage(['id' => $data['id']]);
                $membre->fill(collect($data)->except(['id'])->all());
                $membre->recensement_id = $recensement->id;
                if ($membre->trashed()) {
                    $membre->deleted_at = null;
                }
                $membre->save();
            }
        });
    }

    /**
     * Recalcule et enregistre les compteurs d'un ménage à partir de ses membres enregistrés.
     *
     * @return array<string, int|null>
     */
    public function recomputeCounters(Recensement $recensement, ?int $declaredHandicapes = null): array
    {
        $counters = $this->computeCounters($recensement->membres()->get(), $declaredHandicapes);
        $recensement->forceFill($counters)->save();

        return $counters;
    }

    public function isChef(array|MembreMenage $member): bool
    {
        return Str::lower(trim((string) $this->field($member, 'lien'))) === Str::lower(MembreMenage::LIEN_CHEF);
    }

    /** Âge en années révolues : `age` si connu, sinon calculé depuis `date_naissance`, sinon NULL. */
    public function age(array|MembreMenage $member): ?int
    {
        $age = $this->field($member, 'age');
        if ($age !== null && $age !== '') {
            return (int) $age;
        }

        $naissance = $this->field($member, 'date_naissance');
        if ($naissance === null || $naissance === '') {
            return null;
        }

        try {
            return Carbon::parse($naissance)->age;
        } catch (\Throwable) {
            return null;
        }
    }

    private function sexe(array|MembreMenage $member): ?string
    {
        $sexe = strtoupper(trim((string) $this->field($member, 'sexe')));

        return in_array($sexe, ['M', 'F'], true) ? $sexe : null;
    }

    private function instructionColumn(array|MembreMenage $member): ?string
    {
        $niveau = trim((string) $this->field($member, 'niveau_scolaire'));
        $map = (array) config('census.menage.instruction_niveaux', []);

        return $map[$niveau] ?? null;
    }

    private function field(array|MembreMenage $member, string $key): mixed
    {
        return $member instanceof MembreMenage ? $member->getAttribute($key) : ($member[$key] ?? null);
    }
}
