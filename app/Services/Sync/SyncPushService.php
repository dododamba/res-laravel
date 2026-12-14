<?php

namespace App\Services\Sync;

use App\Enums\MaisonStatut;
use App\Enums\OperateurStatut;
use App\Enums\RecensementStatut;
use App\Exceptions\DuplicateRecordException;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Recensement;
use App\Models\User;
use App\Services\Authorization\RecordWriteAuthorization;
use App\Services\Census\HouseholdCompositionService;
use App\Services\Census\NormalizedRecord;
use App\Services\Census\RecordCompletenessService;
use App\Services\TaxAssignmentService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * [SYNC-001 / BE-005 / SYNC-013 / SEC-004] Réception d'un push hors ligne POST /sync, FICHE PAR FICHE
 * (contrat gelé ref/API_CONTRACT.md §3.6).
 *
 * - Chaque fiche est traitée dans sa propre transaction : une fiche refusée ou en erreur technique
 *   n'annule jamais les autres (plus de lot « tout ou rien »).
 * - Toute exception (y compris TypeError) est capturée par fiche → `rejected` / `server_error`,
 *   message générique (jamais le message interne).
 * - Fiche sans uuid valide → `rejected` / `validation` explicite (plus de `continue` silencieux).
 * - Autorisation (rôle, DEC-041, périmètre, propriétaire) : brique RecordWriteAuthorization (a03),
 *   appelée AVANT toute lecture soumise au scope global.
 * - [BE-001 / BE-022 / DB-005 / DB-014] Données normalisées par RecordCompletenessService (a01) : aucune
 *   valeur inventée, référentiels par identifiant exact (plus de LIKE ni de first()), champ attendu absent
 *   → `incomplete` + `missing_fields` ; donnée invalide → `rejected` / `validation` + `errors`.
 *   Ménage : membres stockés individuellement (HouseholdCompositionService::syncMembers, DEC-014),
 *   compteurs calculés depuis les membres (DEC-042), besoins prioritaires par id.
 * - [SYNC-004 / DB-004 / DEC-010] Fiche existante contrôlée/validée/rejetée : la version terrain la
 *   remplace, statut « soumis », décision précédente historisée (ResubmissionHistorian),
 *   `previous_status` renseigné. L'enquêteur n'est jamais réattribué. `version` +1 à chaque écriture.
 * - [SYNC-005] Rejeu idempotent : même uuid + même contenu (empreinte `sync_hash`) → même résultat, aucune
 *   écriture ; média identique jamais ré-attaché ; `nom_recensement` stable ; fiche archivée côté serveur
 *   ou uuid d'une fiche d'un autre type → `conflict` / `uuid_collision` explicite (plus d'échec SQL permanent).
 * - [BE-034] Opérateur enregistré sans créance → taxes applicables affectées dans la même transaction
 *   (TaxAssignmentService::autoAssignTaxesForOperateur, a01, non modifié).
 */
class SyncPushService
{
    /** Ordre de traitement : ménages, puis habitats (qui peuvent référencer un ménage), puis opérateurs. */
    public const TYPES = [
        'menage' => ['model' => Recensement::class, 'keys' => ['menages', 'recensements'], 'compat' => 'recensements'],
        'habitat' => ['model' => Maison::class, 'keys' => ['habitats', 'maisons'], 'compat' => 'maisons'],
        'operateur' => ['model' => Operateur::class, 'keys' => ['operateurs'], 'compat' => 'operateurs'],
    ];

    private const SERVER_ERROR_MESSAGE = 'Erreur technique lors de l\'enregistrement de cette fiche. Réessayez plus tard.';

    public function __construct(
        private readonly RecordWriteAuthorization $authorization,
        private readonly RecordCompletenessService $completeness,
        private readonly HouseholdCompositionService $composition,
        private readonly ResubmissionHistorian $historian,
        private readonly TaxAssignmentService $taxAssignment,
    ) {}

    /**
     * Valide la forme du corps (422 si aucune liste ou liste mal formée) et renvoie les fiches par type.
     *
     * @return array<string, array<int, mixed>>
     *
     * @throws ValidationException
     */
    public function extractLists(array $payload): array
    {
        $lists = [];
        $errors = [];
        $found = false;

        foreach (self::TYPES as $type => $def) {
            $lists[$type] = [];
            foreach ($def['keys'] as $key) {
                if (! array_key_exists($key, $payload)) {
                    continue;
                }
                $found = true;
                if (! is_array($payload[$key]) || ! array_is_list($payload[$key])) {
                    $errors[$key][] = 'Une liste de fiches est attendue.';

                    continue;
                }
                $lists[$type] = array_merge($lists[$type], $payload[$key]);
            }
        }

        if (! $found) {
            $errors['menages'][] = 'Le corps doit contenir au moins une des listes « menages », « habitats » ou « operateurs ».';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $lists;
    }

    /**
     * Traite toutes les fiches et construit `data` de la réponse (contrat §3.6).
     *
     * @param  array<string, array<int, mixed>>  $lists  sortie de extractLists()
     */
    public function push(?User $user, array $lists): array
    {
        $results = [];
        foreach (self::TYPES as $type => $def) {
            foreach ($lists[$type] ?? [] as $raw) {
                $results[] = $this->processRecord($user, $type, $raw);
            }
        }

        $summary = ['accepted' => 0, 'incomplete' => 0, 'rejected' => 0, 'conflict' => 0];
        $compat = ['recensements' => [], 'maisons' => [], 'operateurs' => []];
        foreach ($results as $result) {
            $summary[$result->status]++;
            if ($result->isStored()) {
                $compat[self::TYPES[$result->type]['compat']][] = $result->uuid;
            }
        }

        return [
            'results' => array_map(fn (SyncRecordResult $r) => $r->toArray(), $results),
            'summary' => $summary,
        ] + $compat;
    }

    /**
     * Une fiche : jamais d'exception vers l'appelant.
     */
    public function processRecord(?User $user, string $type, mixed $raw): SyncRecordResult
    {
        $uuid = null;

        try {
            if (! is_array($raw) || array_is_list($raw) && $raw !== []) {
                return SyncRecordResult::rejected($type, null, 'validation', 'Fiche illisible : un objet est attendu.', ['fiche' => ['Un objet JSON est attendu.']]);
            }

            $rawUuid = $raw['uuid'] ?? $raw['id'] ?? null;
            $uuid = is_string($rawUuid) ? trim($rawUuid) : null;
            if ($uuid === null || $uuid === '') {
                return SyncRecordResult::rejected($type, null, 'validation', 'Fiche sans identifiant (uuid) : elle ne peut pas être enregistrée.', ['uuid' => ['L\'identifiant uuid de la fiche est obligatoire.']]);
            }
            if (! Str::isUuid($uuid)) {
                return SyncRecordResult::rejected($type, $uuid, 'validation', 'Identifiant de fiche invalide.', ['uuid' => ['L\'identifiant doit être un UUID.']]);
            }

            return DB::transaction(fn () => $this->writeRecord($user, $type, $uuid, $raw));
        } catch (SyncRecordOutcome $outcome) {
            return $outcome->result;
        } catch (\Throwable $e) {
            report($e);

            return SyncRecordResult::rejected($type, $uuid, 'server_error', self::SERVER_ERROR_MESSAGE);
        }
    }

    /**
     * Écriture d'une fiche, dans la transaction de la fiche. Lève SyncRecordOutcome pour un refus.
     */
    private function writeRecord(?User $user, string $type, string $uuid, array $raw): SyncRecordResult
    {
        $modelClass = self::TYPES[$type]['model'];

        // 1. Autorisation (SEC-004) : rôle, DEC-041, périmètre, propriétaire de la fiche existante.
        $decision = $this->authorization->canWriteSyncRecord(
            $user,
            $modelClass,
            $uuid,
            $this->scalar($raw, ['quartier_id', 'quartierId']),
            $this->scalar($raw, ['carre_id', 'carreId']),
        );
        if ($decision->denied()) {
            throw new SyncRecordOutcome(new SyncRecordResult(
                $type, $uuid, $decision->syncStatus(), $decision->reason(), $decision->message, $decision->errors,
            ));
        }

        // 1 bis. SYNC-005 : identifiant déjà pris (fiche archivée, autre type) et rejeu idempotent.
        $existing = $modelClass::query()->withoutGlobalScopes()->whereKey($uuid)->first();
        if ($existing !== null && method_exists($existing, 'trashed') && $existing->trashed()) {
            throw new SyncRecordOutcome(SyncRecordResult::conflict($type, $uuid, 'uuid_collision',
                'Cette fiche a été archivée sur le serveur : elle ne peut plus être modifiée depuis le terrain. '
                .'Contactez votre superviseur.'));
        }
        foreach (self::TYPES as $otherType => $def) {
            if ($otherType !== $type && $def['model']::query()->withoutGlobalScopes()->whereKey($uuid)->exists()) {
                throw new SyncRecordOutcome(SyncRecordResult::conflict($type, $uuid, 'uuid_collision',
                    'Cet identifiant est déjà utilisé par une autre fiche sur le serveur.'));
            }
        }

        $hash = $this->contentHash($raw);
        if ($existing !== null && hash_equals((string) $existing->getAttribute('sync_hash'), $hash)) {
            // Même uuid, même contenu : aucune écriture, aucun historique, aucun média ré-attaché.
            $missing = (array) ($existing->getAttribute('champs_manquants') ?? []);

            return $this->storedResult($type, $uuid, $existing, $missing, null, 'Fiche déjà enregistrée (renvoi identique).');
        }

        // 2. Normalisation SANS valeur inventée (BE-001 / DEC-019 / BE-022 : référentiels par id exact).
        $normalized = match ($type) {
            'menage' => $this->completeness->normalizeRecensement($raw),
            'habitat' => $this->completeness->normalizeMaison($raw),
            'operateur' => $this->completeness->normalizeOperateur($raw),
        };
        $errors = $normalized->errors + $this->extraErrors($type, $normalized);
        if ($errors !== []) {
            throw new SyncRecordOutcome(SyncRecordResult::rejected(
                $type, $uuid, 'validation', 'Données invalides : corrigez les champs signalés puis renvoyez la fiche.', $errors,
            ));
        }
        $attributes = $normalized->attributes;

        // 3. Doublon métier (règles existantes, DEC-031 en attente) → conflict / duplicate.
        $this->assertNoDuplicate($type, $uuid, $attributes);

        // 4. Enregistrement.
        /** @var Model $record */
        $record = $modelClass::query()->withoutGlobalScopes()->whereKey($uuid)->lockForUpdate()->first() ?? new $modelClass;
        $isNew = ! $record->exists;

        if ($type === 'menage') {
            // Nom technique de la fiche : jamais remplacé par NULL, stable d'un envoi à l'autre (SYNC-005).
            if ($attributes['nom_recensement'] === null) {
                unset($attributes['nom_recensement']);
                if ($isNew) {
                    $attributes['nom_recensement'] = 'SOC-MOB-'.Str::upper(substr(str_replace('-', '', $uuid), 0, 12));
                }
            }
        }

        // DEC-010 : fiche déjà contrôlée / validée / rejetée → resoumission historisée.
        $oldStatut = $isNew ? null : $this->statusValue($record->getAttribute('statut'));
        $previousStatus = in_array($oldStatut, ResubmissionHistorian::REVIEWED, true) ? $oldStatut : null;
        $snapshot = $previousStatus !== null ? $this->historian->snapshot($record) : [];
        $previous = [
            'validateur_id' => $record->getAttribute('validateur_id'),
            'controleur_id' => $record->getAttribute('controleur_id'),
            'updated_at' => $record->getAttribute('updated_at'),
            'version' => $record->getAttribute('version'),
        ];

        $record->forceFill($attributes);
        $record->setAttribute('id', $uuid);
        if ($type !== 'habitat' && empty($record->getAttribute('uuid'))) {
            $record->setAttribute('uuid', $uuid);
        }
        $record->setAttribute('statut', $this->submittedStatus($type));
        if ($previousStatus !== null) {
            // La décision précédente est historisée ; la nouvelle version attend une nouvelle décision.
            foreach ($this->historian->reviewColumns($record) as $column) {
                $record->setAttribute($column, null);
            }
        }

        // SYNC-004 : l'enquêteur n'est fixé qu'à la création (agent du jeton) ; jamais réattribué.
        if ($isNew) {
            $record->setAttribute('enqueteur_id', $user?->agent?->id);
        }

        // DB-004 : suivi de synchronisation tenu par le serveur.
        $record->setAttribute('version', $isNew ? 1 : ((int) $record->getAttribute('version')) + 1);
        $record->setAttribute('synced_at', now());
        $record->setAttribute('sync_hash', $hash);
        $record->setAttribute('client_updated_at', $this->clientDate($raw));
        $record->setAttribute('device_id', $this->scalar($raw, ['device_id', 'deviceId']) !== null
            ? Str::limit($this->scalar($raw, ['device_id', 'deviceId']), 100, '') : $record->getAttribute('device_id'));
        $record->save();

        if ($type === 'menage') {
            try {
                // DEC-014 : membres stockés un par un (chef = lien « Chef »), compteurs déjà calculés (DEC-042).
                $this->composition->syncMembers($record, $normalized->members);
            } catch (DuplicateRecordException $e) {
                throw new SyncRecordOutcome(SyncRecordResult::conflict($type, $uuid, 'uuid_collision', $e->getMessage()));
            }
            $record->priorites()->sync($normalized->priorites);
        }

        if ($type === 'operateur' && ! $record->taxesAffectees()->exists()) {
            // BE-034 : créances fiscales affectées dès l'enregistrement (même règle que la 1re consultation
            // GET /operators/{id}/taxes), dans la transaction de la fiche.
            $this->taxAssignment->autoAssignTaxesForOperateur($record);
        }

        if ($type === 'habitat' && is_array($raw['documents'] ?? null)) {
            foreach ($raw['documents'] as $doc) {
                $this->legacyAttachMedia($record, $doc);
            }
        }

        if ($previousStatus !== null) {
            $this->historian->record($record, $previousStatus, $previous, $snapshot, $user);

            return $this->storedResult($type, $uuid, $record, $normalized->missingFields, $previousStatus,
                'Fiche renvoyée : elle remplace la version « '.$previousStatus.' » et repart en validation.');
        }

        return $this->storedResult($type, $uuid, $record, $normalized->missingFields);
    }

    /** Contrôles complémentaires au service de complétude, propres au push. */
    private function extraErrors(string $type, NormalizedRecord $normalized): array
    {
        $errors = [];

        if ($type === 'menage') {
            foreach ($normalized->members as $i => $member) {
                if ($member['id'] === null || ! Str::isUuid((string) $member['id'])) {
                    $errors["members.$i.uuid"][] = 'Identifiant de membre invalide (UUID attendu).';
                }
            }
        }

        // Habitat rattaché à un ménage : le ménage doit exister (sinon violation de clé étrangère).
        $recensementId = $normalized->attributes['recensement_id'] ?? null;
        if ($type === 'habitat' && $recensementId !== null
            && ! Recensement::query()->withoutGlobalScopes()->whereKey($recensementId)->exists()) {
            $errors['recensement_id'][] = 'Ménage inconnu : synchronisez d\'abord le ménage.';
        }

        return $errors;
    }

    private function submittedStatus(string $type): \BackedEnum
    {
        return match ($type) {
            'menage' => RecensementStatut::SOUMIS,
            'habitat' => MaisonStatut::SOUMIS,
            'operateur' => OperateurStatut::SOUMIS,
        };
    }

    /** @param array<int, string> $missingFields */
    private function storedResult(string $type, string $uuid, Model $record, array $missingFields, ?string $previousStatus = null, string $message = ''): SyncRecordResult
    {
        $incomplete = $missingFields !== [];

        return new SyncRecordResult(
            $type,
            $uuid,
            $incomplete ? SyncRecordResult::INCOMPLETE : SyncRecordResult::ACCEPTED,
            null,
            $message !== '' ? $message : ($incomplete ? 'Fiche enregistrée, incomplète : à compléter.' : 'Fiche enregistrée.'),
            [],
            $missingFields,
            $this->statusValue($record->getAttribute('statut')),
            $previousStatus,
            $record->getAttribute('updated_at')?->toIso8601String(),
        );
    }

    private function assertNoDuplicate(string $type, string $uuid, array $a): void
    {
        $message = null;
        if ($type === 'menage' && ! empty($a['chef_telephone']) && ! empty($a['adresse'])) {
            if (Recensement::where('chef_telephone', $a['chef_telephone'])->where('adresse', $a['adresse'])->where('id', '!=', $uuid)->exists()) {
                $message = 'Un ménage avec le même numéro de téléphone et la même adresse existe déjà.';
            }
        }
        if ($type === 'habitat' && ! empty($a['adresse']) && ! empty($a['numero_porte']) && ! empty($a['carre_id'])) {
            if (Maison::where('adresse', $a['adresse'])->where('numero_porte', $a['numero_porte'])->where('carre_id', $a['carre_id'])->where('id', '!=', $uuid)->exists()) {
                $message = 'Une habitation avec la même adresse, le même numéro de porte et dans le même carré existe déjà.';
            }
        }
        if ($type === 'operateur') {
            // RCCM / NIF : index uniques en base (archivés compris) → contrôle sans scope ni filtre d'archivage.
            $all = fn () => Operateur::query()->withoutGlobalScopes()->where('id', '!=', $uuid);
            if (! empty($a['rccm']) && $all()->where('rccm', $a['rccm'])->exists()) {
                $message = 'Ce numéro RCCM est déjà enregistré pour un autre opérateur économique.';
            } elseif (! empty($a['nif']) && $all()->where('nif', $a['nif'])->exists()) {
                $message = 'Ce numéro NIF est déjà enregistré pour un autre opérateur économique.';
            } elseif (! empty($a['nom_commercial']) && Operateur::where('nom_commercial', $a['nom_commercial'])->where('id', '!=', $uuid)->exists()) {
                $message = 'Cet opérateur économique a déjà été recensé.';
            }
        }

        if ($message !== null) {
            throw new SyncRecordOutcome(SyncRecordResult::conflict($type, $uuid, 'duplicate', $message));
        }
    }

    /** Clés de suivi local du mobile, sans valeur métier : exclues de l'empreinte de rejeu. */
    private const VOLATILE_KEYS = ['status', 'syncStatus', 'sync_status', 'lastError', 'attempts'];

    /**
     * Empreinte SHA-256 du contenu reçu (clés triées récursivement) : même contenu = même empreinte,
     * quel que soit l'ordre des clés JSON.
     */
    private function contentHash(array $raw): string
    {
        $canon = function (mixed $v) use (&$canon): mixed {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($canon, $v);
        };

        $data = array_diff_key($raw, array_flip(self::VOLATILE_KEYS));

        return hash('sha256', json_encode($canon($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function statusValue(mixed $statut): ?string
    {
        return $statut instanceof \BackedEnum ? (string) $statut->value : ($statut === null ? null : (string) $statut);
    }

    /** Horodatage de dernière modification sur le téléphone (facultatif, ignoré s'il est illisible). */
    private function clientDate(array $raw): ?Carbon
    {
        $value = $this->scalar($raw, ['client_updated_at', 'clientUpdatedAt', 'updatedAt', 'updated_at']);
        if ($value === null) {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Premier alias scalaire non vide, sinon NULL (jamais de tableau transmis à la brique). */
    private function scalar(array $raw, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $raw[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function legacyAttachMedia(Maison $maison, mixed $doc): void
    {
        $base64 = is_array($doc) ? ($doc['base64'] ?? $doc['preview'] ?? null) : null;
        if (! is_string($base64) || ! (str_starts_with($base64, 'data:') || strlen($base64) > 100)) {
            return;
        }
        try {
            $ext = 'jpg';
            $data = $base64;
            if (preg_match('/^data:image\/(\w+);base64,/', $base64, $mm)) {
                $ext = strtolower($mm[1]);
                $data = substr($base64, strpos($base64, ',') + 1);
            } elseif (preg_match('/^data:application\/pdf;base64,/', $base64)) {
                $ext = 'pdf';
                $data = substr($base64, strpos($base64, ',') + 1);
            }
            $decoded = base64_decode($data);
            if ($decoded === false) {
                return;
            }
            // SYNC-005 : un même fichier n'est jamais attaché deux fois à la même fiche.
            $mediaHash = hash('sha256', $decoded);
            if ($maison->media()->get()->contains(fn ($m) => $m->getCustomProperty('sync_hash') === $mediaHash)) {
                return;
            }
            $tmp = sys_get_temp_dir().'/'.Str::uuid().'.'.$ext;
            file_put_contents($tmp, $decoded);
            $type = $doc['type'] ?? 'facade';
            $maison->addMedia($tmp)->withCustomProperties(['sync_hash' => $mediaHash])->toMediaCollection(in_array($type, ['foncier', 'cadastre'], true) ? 'documents_cadastre' : 'photos_habitation');
        } catch (\Throwable $e) {
            Log::warning('Erreur lors de l\'attachement du média base64: '.$e->getMessage());
        }
    }
}
