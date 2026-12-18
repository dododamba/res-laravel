<?php

namespace App\Http\Controllers\Api\v1;

use App\Enums\MaisonStatut;
use App\Enums\OperateurStatut;
use App\Enums\RecensementStatut;
use App\Exceptions\DuplicateRecordException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveRecensementRequest;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Recensement;
use App\Services\AgentScopeService;
use App\Services\Authorization\RecordWriteAuthorization;
use App\Services\Census\RecordCompletenessService;
use App\Services\TaxAssignmentService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SurveyApiController extends Controller
{
    use ApiResponse; // Fournit buildResponse() et renderData() unifiés

    public function __construct(
        protected TaxAssignmentService $assignmentService,
        protected AgentScopeService $scopeService,
        protected RecordCompletenessService $completeness
    ) {}

    /**
     * Endpoint API : Création d'une enquête de Ménage (Recensement)
     */
    public function createRecensement(SaveRecensementRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $quartierId = $validated['quartier_id'] ?? $validated['quartierId'] ?? null;
        if ($quartierId && ! $this->scopeService->canAccessQuartier($quartierId)) {
            return $this->buildResponse(
                success: false,
                message: "Accès refusé : Vous n'êtes pas autorisé à enregistrer des données pour ce quartier.",
                statusCode: 403
            );
        }

        $rec = DB::transaction(function () use ($validated) {
            $recensement = new Recensement;
            $recensement->fill($validated);

            // BE-006 : l'uuid fourni par le client est aussi l'id serveur (avant : id NULL → insertion en
            // échec dès qu'un uuid était transmis) ; à défaut, un uuid est généré.
            if (empty($recensement->uuid)) {
                $recensement->uuid = (string) Str::uuid();
            }
            $recensement->id = $recensement->uuid;

            // BE-006 : l'enquêteur est l'agent du jeton (colonne non assignable en masse, BE-014).
            $recensement->enqueteur_id = auth()->user()?->agent?->id;

            if (empty($recensement->nom_recensement)) {
                $recensement->nom_recensement = 'SOC-MOB-'.uniqid();
            }

            $recensement->statut = RecensementStatut::SOUMIS;

            // Assignation automatique de l'agent enquêteur connecté via Sanctum
            // Check duplicate: Règle 6 : Détection de doublons (même téléphone principal + même adresse)
            $tel = $validated['chefTelephone'] ?? $validated['chef_telephone'] ?? null;
            $adr = $validated['adresse'] ?? null;
            if ($tel && $adr) {
                $exists = Recensement::where('chef_telephone', $tel)
                    ->where('adresse', $adr)
                    ->exists();
                if ($exists) {
                    throw new DuplicateRecordException('Un ménage avec le même numéro de téléphone et la même adresse existe déjà.');
                }
            }

            $recensement->save();

            // Synchronisation de la relation pivot Many-to-Many des besoins prioritaires
            if (isset($validated['priorites'])) {
                $recensement->priorites()->sync($validated['priorites']);
            }

            // Journalisation de l'historique de statut
            $recensement->historiques()->create([
                'action' => RecensementStatut::SOUMIS->value,
                'details' => [
                    'message' => 'Soumission de la fiche de recensement du ménage via l\'API mobile',
                    'chef_de_menage' => "{$recensement->chef_prenom} {$recensement->chef_nom}",
                    'matricule_enqueteur' => $recensement->enqueteur?->matricule,
                ],
                'user_identifier' => auth()->user()?->email ?? 'api-system',
            ]);

            return $recensement;
        });

        return $this->buildResponse(
            success: true,
            message: 'Ménage créé avec succès.',
            data: [
                'id' => $rec->id,
                'uuid' => $rec->uuid,
                'statut' => $rec->statut->value,
            ],
            statusCode: 201
        );
    }

    /** FORM-001 : localisation facultative ici, mais existante et cohérente si elle est transmise (422). */
    private function assertLocation(?string $quartierId, ?string $carreId): void
    {
        $decision = $quartierId || $carreId ? app(RecordWriteAuthorization::class)->validateLocation($quartierId, $carreId) : null;
        if ($decision !== null) {
            throw ValidationException::withMessages($decision->errors);
        }
    }

    /**
     * Attache un média encodé en Base64 à la maison.
     */
    protected function attachBase64Media(Maison $maison, string $base64String, string $docType): void
    {
        try {
            $ext = 'jpg';
            $dataStr = $base64String;

            if (preg_match('/^data:image\/(\w+);base64,/', $base64String, $matches)) {
                $ext = strtolower($matches[1]);
                $dataStr = substr($base64String, strpos($base64String, ',') + 1);
            } elseif (preg_match('/^data:application\/pdf;base64,/', $base64String)) {
                $ext = 'pdf';
                $dataStr = substr($base64String, strpos($base64String, ',') + 1);
            }

            $decoded = base64_decode($dataStr);
            if ($decoded === false) {
                return;
            }

            $tempPath = sys_get_temp_dir().'/'.Str::uuid().'.'.$ext;
            file_put_contents($tempPath, $decoded);

            $collection = ($docType === 'foncier' || $docType === 'cadastre') ? 'documents_cadastre' : 'photos_habitation';
            $maison->addMedia($tempPath)->toMediaCollection($collection);
        } catch (\Throwable $e) {
            Log::warning("Erreur lors de l'attachement du média base64: ".$e->getMessage());
        }
    }

    /**
     * Endpoint API : Création d'une fiche d'habitation (Maison)
     */
    public function createMaison(Request $request): JsonResponse
    {
        $data = $request->json()->all();
        if (empty($data)) {
            return $this->buildResponse(false, 'Données JSON invalides.', [], ['payload' => 'JSON requis'], 400);
        }

        // BE-001 / DEC-019 : aucun champ deviné (plus d'adresse vide ni de compteur à 0 par défaut) ;
        // BE-022 : référentiels par identifiant exact (plus de LIKE) ; donnée invalide → 422.
        $normalized = $this->completeness->normalizeMaison($data)->throwIfInvalid();

        $maison = new Maison;
        $maison->id = $data['uuid'] ?? $data['id'] ?? (string) Str::uuid();
        $maison->fill($normalized->attributes);
        $maison->statut = MaisonStatut::SOUMIS;

        $this->assertLocation($maison->quartier_id, $maison->carre_id);
        $allowed = $maison->carre_id
            ? $this->scopeService->canAccessCarre($maison->carre_id)
            : (! $maison->quartier_id || $this->scopeService->canAccessQuartier($maison->quartier_id));
        if (! $allowed) {
            return $this->buildResponse(
                success: false,
                message: "Accès refusé : Vous n'êtes pas autorisé à enregistrer une habitation dans cette zone.",
                statusCode: 403
            );
        }

        if (auth()->check() && auth()->user()->agent) {
            $maison->enqueteur_id = auth()->user()->agent->id;
        }

        // Check duplicate: Règle 2 : Détection de doublons (même adresse + même numéro de porte + même carré)
        $porte = $maison->numero_porte;
        $adr = $maison->adresse;
        $carreId = $maison->carre_id;
        if ($adr && $porte && $carreId) {
            $exists = Maison::where('adresse', $adr)
                ->where('numero_porte', $porte)
                ->where('carre_id', $carreId)
                ->exists();
            if ($exists) {
                throw new DuplicateRecordException('Une habitation avec la même adresse, le même numéro de porte et dans le même carré existe déjà.');
            }
        }

        $maison->save();

        // Attachement des photos et documents Base64
        if (isset($data['documents']) && is_array($data['documents'])) {
            foreach ($data['documents'] as $doc) {
                $base64 = $doc['base64'] ?? $doc['preview'] ?? null;
                if ($base64 && is_string($base64) && (str_starts_with($base64, 'data:') || strlen($base64) > 100)) {
                    $this->attachBase64Media($maison, $base64, $doc['type'] ?? 'facade');
                }
            }
        }

        return $this->buildResponse(
            success: true,
            message: 'Habitat créé avec succès.',
            data: ['id' => $maison->id],
            statusCode: 201
        );
    }

    /**
     * Endpoint API : Création d'un opérateur économique.
     */
    public function createOperateur(Request $request): JsonResponse
    {
        $data = $request->json()->all();
        if (empty($data)) {
            return $this->buildResponse(false, 'Données JSON invalides.', [], ['payload' => 'JSON requis'], 400);
        }

        // BE-001 / DEC-019 : plus de nom généré (ENT-MOB-…), plus de raison sociale recopiée du nom
        // commercial, plus de carré/quartier par défaut (Carre::first()) ; référentiels par id (BE-022).
        $normalized = $this->completeness->normalizeOperateur($data)->throwIfInvalid();

        $op = new Operateur;
        $op->id = $data['uuid'] ?? (string) Str::uuid();
        $op->uuid = $op->id;
        $op->fill($normalized->attributes);
        $op->statut = OperateurStatut::SOUMIS;

        $this->assertLocation($op->quartier_id, $op->carre_id);
        if ($op->quartier_id && ! $this->scopeService->canAccessQuartier($op->quartier_id)) {
            return $this->buildResponse(
                success: false,
                message: "Accès refusé : Vous n'êtes pas autorisé à enregistrer un opérateur dans ce quartier.",
                statusCode: 403
            );
        }

        // Check duplicate: Règle 3 & 4 : RCCM & NIF Uniqueness, Règle 5 : raison sociale / nom commercial in campaign
        $rccm = $op->rccm;
        $nif = $op->nif;
        $nom = $op->nom_commercial;
        if ($rccm) {
            $exists = Operateur::where('rccm', $rccm)->exists();
            if ($exists) {
                throw new DuplicateRecordException('Ce numéro RCCM est déjà enregistré pour un autre opérateur économique.');
            }
        }
        if ($nif) {
            $exists = Operateur::where('nif', $nif)->exists();
            if ($exists) {
                throw new DuplicateRecordException('Ce numéro NIF est déjà enregistré pour un autre opérateur économique.');
            }
        }
        if ($nom) {
            $exists = Operateur::where('nom_commercial', $nom)->exists();
            if ($exists) {
                throw new DuplicateRecordException('Cet opérateur économique a déjà été recensé.');
            }
        }

        if (auth()->check() && auth()->user()->agent) {
            $op->enqueteur_id = auth()->user()->agent->id;
        }

        // BE-018 : opérateur et créances fiscales dans une seule transaction (plus d'opérateur sans ses taxes).
        DB::transaction(function () use ($op) {
            $op->save();

            if ($op->categorie_id) {
                $this->assignmentService->autoAssignTaxesForOperateur($op);
            }
        });

        return $this->buildResponse(
            success: true,
            message: 'Opérateur économique créé avec succès.',
            data: ['id' => $op->id, 'uuid' => $op->uuid],
            statusCode: 201
        );
    }
}
