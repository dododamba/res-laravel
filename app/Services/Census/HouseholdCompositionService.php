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
 * - Un compteur dont une donnée de membre manque (sexe, âge, niveau, handicap…) vaut NULL : on ne
 *   devine pas (DEC-019). Le total `nombre_personnes` = nombre de membres.
 * - DEC-045 : (a) le chef compte parmi les jeunes s'il est dans la tranche, jamais parmi les enfants ;
 *   (b) instruction de tous les membres ; (c) « Préscolaire » → `instruction_prescolaire` ;
 *   (d) `nombre_handicapes` = somme des membres marqués `est_handicape`.
 * - Seuils d'âge, portée et table des niveaux : config/census.php (DEC-015 / DEC-016 / DEC-045).
 */
class HouseholdCompositionService
{
    public const COUNTERS = [
        'nombre_personnes', 'nombre_hommes', 'nombre_femmes', 'nombre_enfants', 'nombre_jeunes',
        'nombre_handicapes', 'instruction_aucun', 'instruction_prescolaire', 'instruction_primaire',
        'instruction_secondaire', 'instruction_superieur',
    ];

    private const INSTRUCTION_COUNTERS = [
        'instruction_aucun', 'instruction_prescolaire', 'instruction_primaire', 'instruction_secondaire',
        'instruction_superieur',
    ];

    /**
     * Calcule les compteurs du ménage. Aucune valeur de compteur envoyée par le client n'est reprise
     * (DEC-042), à une exception transitoire près : voir $declaredHandicapes.
     *
     * @param  iterable<array<string, mixed>|MembreMenage>  $members  membres (tableaux normalisés ou modèles), chef compris
     * @param  int|null  $declaredHandicapes  nombre déclaré au niveau du ménage (mobile actuel). Utilisé SEULEMENT si
     *                                        `census.menage.handicap_repli_declare` est vrai ET qu'aucun membre ne porte
     *                                        l'information `est_handicape` (fiche saisie avant la saisie par membre,
     *                                        DEC-047 lot 3). Dès qu'un membre la porte, seule la somme des membres compte.
     * @return array<string, int|null> colonne => valeur (NULL = inconnu)
     */
    public function computeCounters(iterable $members, ?int $declaredHandicapes = null): array
    {
        $members = collect($members)->values();
        $counters = array_fill_keys(self::COUNTERS, null);

        if ($members->isEmpty()) {
            $counters['nombre_handicapes'] = $this->declaredHandicapesFallback($declaredHandicapes);

            return $counters;
        }

        $counters['nombre_personnes'] = $members->count();

        $sexes = $members->map(fn ($m) => $this->sexe($m));
        if ($sexes->every(fn ($s) => $s !== null)) {
            $counters['nombre_hommes'] = $sexes->filter(fn ($s) => $s === 'M')->count();
            $counters['nombre_femmes'] = $sexes->filter(fn ($s) => $s === 'F')->count();
        }

        $enfantMax = (int) config('census.menage.enfant_age_max_exclu');
        $jeuneMin = (int) config('census.menage.jeune_age_min');
        $jeuneMax = (int) config('census.menage.jeune_age_max');

        // DEC-045 (a) : le chef n'est jamais compté parmi les enfants (son âge n'est donc pas requis ici).
        $agesHorsChef = $members->reject(fn ($m) => $this->isChef($m))->map(fn ($m) => $this->age($m));
        if ($agesHorsChef->every(fn ($a) => $a !== null)) {
            $counters['nombre_enfants'] = $agesHorsChef->filter(fn ($a) => $a < $enfantMax)->count();
        }

        // DEC-045 (a) : jeunes = tous les membres, chef compris s'il est dans la tranche.
        $ages = $members->map(fn ($m) => $this->age($m));
        if ($ages->every(fn ($a) => $a !== null)) {
            $counters['nombre_jeunes'] = $ages->filter(fn ($a) => $a >= $jeuneMin && $a <= $jeuneMax)->count();
        }

        // DEC-045 (d) : somme des membres marqués handicapés ; NULL si l'information manque pour un membre.
        $handicaps = $members->map(fn ($m) => $this->handicape($m));
        if ($handicaps->every(fn ($h) => $h !== null)) {
            $counters['nombre_handicapes'] = $handicaps->filter()->count();
        } elseif ($handicaps->every(fn ($h) => $h === null)) {
            $counters['nombre_handicapes'] = $this->declaredHandicapesFallback($declaredHandicapes, $counters['nombre_personnes']);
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
     * Mêmes personnes (id) avec les mêmes lien, sexe, âge, handicap et niveau : les données dont dépendent les compteurs.
     *
     * @param  iterable<array<string, mixed>|MembreMenage>  $a
     * @param  iterable<array<string, mixed>|MembreMenage>  $b
     */
    public function sameComposition(iterable $a, iterable $b): bool
    {
        $signature = fn (iterable $members) => collect($members)->mapWithKeys(fn ($m) => [
            (string) $this->field($m, 'id') => [$this->isChef($m), $this->sexe($m), $this->age($m), $this->handicape($m), $this->instructionColumn($m)],
        ])->sortKeys()->all();

        return $signature($a) === $signature($b);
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

    /**
     * Repli transitoire (DEC-045 d, saisie par membre pas encore livrée sur le mobile).
     * BE-038 / DEC-053 : un nombre déclaré supérieur au nombre de personnes calculé est incohérent → NULL
     * (inconnu, la fiche devient incomplète). Jamais de plafonnement (DEC-019), jamais de rejet.
     * Sans membre, le nombre de personnes est inconnu : pas de borne applicable.
     */
    private function declaredHandicapesFallback(?int $declared, ?int $nombrePersonnes = null): ?int
    {
        if (! config('census.menage.handicap_repli_declare', false) || $declared === null) {
            return null;
        }
        if ($nombrePersonnes !== null && $declared > $nombrePersonnes) {
            return null;
        }

        return $declared;
    }

    private function handicape(array|MembreMenage $member): ?bool
    {
        $value = $this->field($member, 'est_handicape');
        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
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
