<?php

namespace App\Services\Sync;

use App\Enums\EntrepriseTaille;
use App\Enums\MaisonStatut;
use App\Enums\OperateurStatut;
use App\Enums\RecensementStatut;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Assainissement;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\CategorieActivite;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\GestionDechet;
use App\Models\Parameters\Secteur;
use App\Models\Parameters\SourceEau;
use App\Models\Parameters\SourceEnergie;
use App\Models\Parameters\TypeBatiment;
use App\Models\Parameters\TypePropriete;
use App\Models\Recensement;
use App\Models\User;
use App\Services\Authorization\RecordWriteAuthorization;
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
            $uuid = Str::lower($uuid);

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

        // 2. Données de la fiche.
        $attributes = match ($type) {
            'menage' => $this->legacyRecensement($raw),
            'habitat' => $this->legacyMaison($raw),
            'operateur' => $this->legacyOperateur($raw),
        };

        $this->assertNoDuplicate($type, $uuid, $attributes);

        /** @var Model $record */
        $record = $modelClass::query()->withoutGlobalScopes()->whereKey($uuid)->first() ?? new $modelClass;
        $record->forceFill(collect($attributes)->except(['priorites', 'documents'])->all());
        $record->setAttribute('id', $uuid);
        if ($type !== 'habitat' && empty($record->getAttribute('uuid'))) {
            $record->setAttribute('uuid', $uuid);
        }
        if ($user?->agent) {
            $record->setAttribute('enqueteur_id', $user->agent->id);
        }
        $record->save();

        if ($type === 'menage') {
            $record->priorites()->sync($attributes['priorites'] ?? []);
        }

        if ($type === 'habitat') {
            foreach ($attributes['documents'] ?? [] as $doc) {
                $this->legacyAttachMedia($record, $doc);
            }
        }

        $statut = $record->getAttribute('statut');

        return new SyncRecordResult(
            $type, $uuid, SyncRecordResult::ACCEPTED, null, 'Fiche enregistrée.', [], [],
            $statut instanceof \BackedEnum ? $statut->value : $statut,
            null,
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
            if (! empty($a['rccm']) && Operateur::where('rccm', $a['rccm'])->where('id', '!=', $uuid)->exists()) {
                $message = 'Ce numéro RCCM est déjà enregistré pour un autre opérateur économique.';
            } elseif (! empty($a['nif']) && Operateur::where('nif', $a['nif'])->where('id', '!=', $uuid)->exists()) {
                $message = 'Ce numéro NIF est déjà enregistré pour un autre opérateur économique.';
            } elseif (! empty($a['nom_commercial']) && Operateur::where('nom_commercial', $a['nom_commercial'])->where('id', '!=', $uuid)->exists()) {
                $message = 'Cet opérateur économique a déjà été recensé.';
            }
        }

        if ($message !== null) {
            throw new SyncRecordOutcome(SyncRecordResult::conflict($type, $uuid, 'duplicate', $message));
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

    // ------------------------------------------------------------------------------------------
    // Correspondance historique des champs (reprise à l'identique du contrôleur d'origine ;
    // remplacée par RecordCompletenessService dans le lot BE-001).
    // ------------------------------------------------------------------------------------------

    private function legacyRecensement(array $recData): array
    {
        $m = [];
        $m['chefNom'] = $recData['chefNom'] ?? 'Inconnu';
        $m['chefPrenom'] = $recData['chefPrenom'] ?? 'Inconnu';
        $m['chefSexe'] = $recData['chefSexe'] ?? 'M';
        $m['chefAge'] = isset($recData['chefAge']) ? (int) $recData['chefAge'] : 35;
        $m['chefTelephone'] = $recData['telephonePrincipal'] ?? $recData['chefTelephone'] ?? '0600000000';
        $m['chefEmail'] = $recData['chefEmail'] ?? null;
        $m['observations'] = trim(($recData['observations'] ?? '')."\n".'Situation Matrimoniale: '.($recData['situationMatrimoniale'] ?? 'Marié(e)')."\n".'Profession du Chef: '.($recData['chefProfession'] ?? 'Sans'));
        $m['quartier_id'] = $recData['quartierId'] ?? $recData['quartier_id'] ?? null;
        $m['carre_id'] = $recData['carreId'] ?? $recData['carre_id'] ?? null;
        $m['secteur_id'] = $recData['secteurId'] ?? $recData['secteur_id'] ?? null;
        $m['avenue_id'] = $recData['avenueId'] ?? $recData['avenue_id'] ?? null;
        $m['numeroPorte'] = $recData['numeroPorte'] ?? $recData['numero_porte'] ?? '1';
        $m['adresse'] = $recData['adresse'] ?? 'Adresse Terrain';
        $hommes = (int) ($recData['hommes'] ?? $recData['nombreHommes'] ?? 1);
        $femmes = (int) ($recData['femmes'] ?? $recData['nombreFemmes'] ?? 1);
        $m['nombreHommes'] = $hommes;
        $m['nombreFemmes'] = $femmes;
        $m['nombreEnfants'] = (int) ($recData['enfants'] ?? $recData['nombreEnfants'] ?? 0);
        $m['nombreJeunes'] = (int) ($recData['jeunes'] ?? $recData['nombreJeunes'] ?? 0);
        $m['nombreHandicapes'] = (int) ($recData['handicap'] ?? $recData['nombreHandicapes'] ?? 0);
        $m['nombrePersonnes'] = $hommes + $femmes;
        $instruction = $recData['chefInstruction'] ?? 'Aucun';
        $m['instructionAucun'] = $instruction === 'Aucun' ? 1 : 0;
        $m['instructionPrimaire'] = $instruction === 'Primaire' ? 1 : 0;
        $m['instructionSecondaire'] = in_array($instruction, ['Moyen', 'Secondaire'], true) ? 1 : 0;
        $m['instructionSuperieur'] = $instruction === 'Supérieur' ? 1 : 0;
        $m['nom_recensement'] = $recData['nom_recensement'] ?? 'SOC-MOB-'.uniqid();
        $m['statut'] = RecensementStatut::SOUMIS;
        $m['gps_latitude'] = $recData['gpsLatitude'] ?? $recData['gps_latitude'] ?? null;
        $m['gps_longitude'] = $recData['gpsLongitude'] ?? $recData['gps_longitude'] ?? null;

        $snake = [];
        foreach ($m as $k => $v) {
            $snake[Str::snake($k)] = $v;
        }
        $priorites = $recData['priorites'] ?? [];
        if (empty($priorites) && ($b = BesoinPrioritaire::first())) {
            $priorites = [$b->id];
        }
        $snake['priorites'] = $priorites;

        return $snake;
    }

    private function legacyMaison(array $d): array
    {
        return [
            'numero_porte' => $d['numero_porte'] ?? $d['numeroPorte'] ?? null,
            'adresse' => $d['adresse'] ?? '',
            'nombre_hommes' => (int) ($d['nombre_hommes'] ?? $d['nombreHommes'] ?? 0),
            'nombre_femmes' => (int) ($d['nombre_femmes'] ?? $d['nombreFemmes'] ?? 0),
            'nombre_enfants' => (int) ($d['nombre_enfants'] ?? $d['nombreEnfants'] ?? 0),
            'annee_construction' => isset($d['anneeConstruction']) || isset($d['annee_construction']) ? (int) ($d['anneeConstruction'] ?? $d['annee_construction']) : null,
            'nombre_pieces' => isset($d['nombrePieces']) || isset($d['nombre_pieces']) ? (int) ($d['nombrePieces'] ?? $d['nombre_pieces']) : null,
            'nombre_etages' => isset($d['nombreEtages']) || isset($d['nombre_etages']) ? (int) ($d['nombreEtages'] ?? $d['nombre_etages']) : null,
            'occupation' => $d['occupation'] ?? null,
            'materiau_murs' => $d['materiauMurs'] ?? $d['materiau_murs'] ?? null,
            'materiau_toiture' => $d['materiauToiture'] ?? $d['materiau_toiture'] ?? null,
            'materiau_sol' => $d['materiauSol'] ?? $d['materiau_sol'] ?? null,
            'etat_general' => $d['etatGeneral'] ?? $d['etat_general'] ?? null,
            'acces_voirie' => $d['accesVoirie'] ?? $d['acces_voirie'] ?? null,
            'acces_internet' => $d['accesInternet'] ?? $d['acces_internet'] ?? null,
            'carre_id' => $d['carre_id'] ?? $d['carreId'] ?? null,
            'recensement_id' => $d['recensement_id'] ?? $d['recensementId'] ?? null,
            'reference_cadastrale' => $d['reference_cadastrale'] ?? $d['referenceCadastrale'] ?? null,
            'usage_principal_id' => $this->legacyParam($d['usage_principal_id'] ?? $d['usagePrincipalId'] ?? $d['usage_principal'] ?? $d['usage'] ?? null, CategorieActivite::class),
            'type_construction_id' => $this->legacyParam($d['type_construction_id'] ?? $d['typeConstructionId'] ?? $d['type_construction'] ?? $d['typeHabitation'] ?? null, TypeBatiment::class),
            'statut_foncier_id' => $this->legacyParam($d['statut_foncier_id'] ?? $d['statutFoncierId'] ?? $d['statut_foncier'] ?? $d['statutFoncier'] ?? null, TypePropriete::class),
            'source_eau_id' => $this->legacyParam($d['source_eau_id'] ?? $d['sourceEauId'] ?? $d['source_eau'] ?? $d['accesEau'] ?? null, SourceEau::class),
            'source_energie_id' => $this->legacyParam($d['source_energie_id'] ?? $d['sourceEnergieId'] ?? $d['source_energie'] ?? $d['accesElectricite'] ?? null, SourceEnergie::class),
            'assainissement_id' => $this->legacyParam($d['assainissement_id'] ?? $d['assainissementId'] ?? $d['assainissement'] ?? $d['accesAssainissement'] ?? null, Assainissement::class),
            'gestion_dechet_id' => $this->legacyParam($d['gestion_dechet_id'] ?? $d['gestionDechetId'] ?? $d['gestion_dechet'] ?? $d['gestionDechets'] ?? null, GestionDechet::class),
            'gps_latitude' => $d['gps_latitude'] ?? $d['gpsLatitude'] ?? null,
            'gps_longitude' => $d['gps_longitude'] ?? $d['gpsLongitude'] ?? null,
            'gps_altitude' => $d['gps_altitude'] ?? $d['gpsAltitude'] ?? null,
            'gps_precision' => $d['gps_precision'] ?? $d['gpsPrecision'] ?? null,
            'gps_date_capture' => $d['gps_date_capture'] ?? $d['gpsDateCapture'] ?? null,
            'proprietaire_nom' => $d['proprietaire_nom'] ?? $d['proprietaireNom'] ?? null,
            'proprietaire_telephone' => $d['proprietaire_telephone'] ?? $d['proprietaireTelephone'] ?? null,
            'statut' => MaisonStatut::SOUMIS,
            'documents' => is_array($d['documents'] ?? null) ? $d['documents'] : [],
        ];
    }

    private function legacyOperateur(array $o): array
    {
        $m = [];
        $m['nom_commercial'] = $o['nomCommercial'] ?? 'Inconnu';
        $m['nom_entreprise'] = ($o['raisonSociale'] ?? null) ?: ($o['nomCommercial'] ?? 'Inconnu');
        $parts = explode(' ', $o['promoteur'] ?? 'Inconnu', 2);
        $m['promoteur_prenom'] = $parts[0] ?? 'Inconnu';
        $m['promoteur_nom'] = $parts[1] ?? 'Inconnu';
        $m['telephone'] = $o['telephone'] ?? null;
        $m['email'] = $o['email'] ?? null;
        $m['adresse'] = $o['adresse'] ?? '';
        $m['rccm'] = $o['rccm'] ?? null;
        $m['nif'] = $o['nif'] ?? null;
        $catName = $o['categorie'] ?? 'Informel';
        $cat = CategorieOperateur::where('nom', 'like', "%{$catName}%")->orWhere('code', 'like', "%{$catName}%")->first()
            ?? CategorieOperateur::first();
        if ($cat) {
            $m['categorie_id'] = $cat->id;
        }
        $secName = $o['secteurActivite'] ?? 'Commerce';
        $sec = Secteur::where('nom', 'like', "%{$secName}%")->orWhere('code', 'like', "%{$secName}%")->first()
            ?? Secteur::first();
        if ($sec) {
            $m['secteur_id'] = $sec->id;
        }
        $effectif = isset($o['effectif']) ? (int) $o['effectif'] : 1;
        $m['effectif_total'] = $effectif;
        $m['effectif_hommes'] = $effectif;
        $m['effectif_femmes'] = 0;
        $m['effectif_permanents'] = $effectif;
        $m['effectif_temporaires'] = 0;
        $m['taille'] = match (true) {
            $effectif < 10 => EntrepriseTaille::MICRO,
            $effectif < 50 => EntrepriseTaille::PETITE,
            $effectif < 250 => EntrepriseTaille::MOYENNE,
            default => EntrepriseTaille::GRANDE,
        };
        $m['adresse_descriptive'] = trim('Situation Fiscale: '.($o['situationFiscale'] ?? 'N/A')."\n".'Statut Local: '.($o['statutLocal'] ?? 'N/A')."\n".'Date de création: '.($o['dateCreation'] ?? 'N/A'));
        $m['statut'] = OperateurStatut::SOUMIS;
        $m['carre_id'] = $o['carreId'] ?? $o['carre_id'] ?? null;
        $m['quartier_id'] = $o['quartierId'] ?? $o['quartier_id'] ?? null;
        $m['gps_latitude'] = $o['gpsLatitude'] ?? $o['gps_latitude'] ?? null;
        $m['gps_longitude'] = $o['gpsLongitude'] ?? $o['gps_longitude'] ?? null;

        return $m;
    }

    private function legacyParam(mixed $value, string $modelClass): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (Str::isUuid($value)) {
            return $value;
        }
        $found = $modelClass::where('id', $value)->orWhere('nom', 'like', "%{$value}%")->orWhere('code', 'like', "%{$value}%")->first();

        return $found ? (string) $found->id : null;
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
            $tmp = sys_get_temp_dir().'/'.Str::uuid().'.'.$ext;
            file_put_contents($tmp, $decoded);
            $type = $doc['type'] ?? 'facade';
            $maison->addMedia($tmp)->toMediaCollection(in_array($type, ['foncier', 'cadastre'], true) ? 'documents_cadastre' : 'photos_habitation');
        } catch (\Throwable $e) {
            Log::warning('Erreur lors de l\'attachement du média base64: '.$e->getMessage());
        }
    }
}
