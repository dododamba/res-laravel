<?php

namespace App\Services\Sync;

use App\Models\Recensement;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * [SYNC-004 / DB-004 / DEC-010] Resoumission terrain d'une fiche déjà passée dans le circuit de
 * validation (contrôlée, validée ou rejetée) : la version terrain remplace la fiche, qui repart au
 * statut « soumis », et l'état de validation précédent est HISTORISÉ (pas d'écrasement silencieux).
 *
 * Tables historique_* (colonnes livrées par a02, migration 2026_12_14_000005) :
 * statut_precedent, statut_nouveau, source, validateur_precedent_id, date_validation_precedente,
 * et `details` (JSON) = copie de la version remplacée.
 */
class ResubmissionHistorian
{
    public const SOURCE = 'resoumission_terrain';

    /** Statuts serveur qui déclenchent l'historisation d'une resoumission. */
    public const REVIEWED = ['controle', 'valide', 'rejete'];

    /**
     * Copie de la version serveur AVANT remplacement (à prendre avant forceFill()).
     */
    public function snapshot(Model $record): array
    {
        $snapshot = ['attributs' => $record->getAttributes()];
        if ($record instanceof Recensement) {
            $snapshot['membres'] = $record->membres()->get()->map(fn ($m) => $m->getAttributes())->all();
            $snapshot['priorites'] = $record->priorites()->pluck('besoins_prioritaires.id')->all();
        }

        return $snapshot;
    }

    /**
     * Enregistre la resoumission dans l'historique de la fiche, après l'écriture de la nouvelle version.
     *
     * @param  array{validateur_id: ?string, controleur_id: ?string, updated_at: mixed, version: mixed}  $previous
     */
    public function record(Model $record, string $previousStatus, array $previous, array $snapshot, ?User $user): void
    {
        $validateur = $previous['validateur_id'] ?? null;
        if ($previousStatus === 'controle' || $validateur === null) {
            $validateur = $previous['controleur_id'] ?? $validateur;
        }

        $record->historiques()->create([
            'action' => self::SOURCE,
            'source' => self::SOURCE,
            'statut_precedent' => $previousStatus,
            'statut_nouveau' => 'soumis',
            'validateur_precedent_id' => $validateur,
            'date_validation_precedente' => $this->reviewDate($record, $previousStatus, $previous['updated_at'] ?? null),
            'details' => [
                'message' => 'Resoumission terrain d\'une fiche « '.$previousStatus.' » : la version terrain remplace la fiche, '
                    .'qui repart en validation (« soumis »). La version remplacée est conservée ci-dessous.',
                'version_remplacee' => $previous['version'] ?? null,
                'version_nouvelle' => $record->getAttribute('version'),
                'contenu_remplace' => $snapshot,
            ],
            'user_identifier' => $user?->email ?? 'sync',
        ]);
    }

    /**
     * Date de la décision précédente : dernière entrée d'historique portant ce statut (workflow),
     * à défaut la dernière mise à jour de la fiche avant resoumission.
     */
    private function reviewDate(Model $record, string $previousStatus, mixed $fallback): mixed
    {
        $date = $record->historiques()
            ->whereIn('action', [$previousStatus, 'validation', 'rejet', 'controle'])
            ->latest('created_at')
            ->value('created_at');

        return $date ?? $fallback;
    }

    /** Colonnes de circuit de validation présentes sur la fiche chargée (operateurs n'a pas de contrôleur). */
    public function reviewColumns(Model $record): array
    {
        return array_values(array_filter(
            ['validateur_id', 'controleur_id'],
            fn ($c) => array_key_exists($c, $record->getAttributes())
        ));
    }
}
