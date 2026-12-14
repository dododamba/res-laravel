<?php

namespace App\Http\Controllers;

use App\Models\Taxe;
use App\Services\AnnualTaxAssessmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * [BE-019 / BE-020 / DEC-044] Action administrateur « Créer les créances de l'exercice ».
 *
 * POST /fiscalite/creances-annuelles (session web, CSRF), champ `annee_fiscale` (entier).
 * Autorisation : TaxePolicy::create (administrateurs ROLE_ADMIN / ROLE_SUPER_ADMIN), à relire par a03.
 * Réponse : redirection arrière avec message flash `success` et `creances_annuelles` (résumé) ; JSON si
 * la requête l'accepte (Accept: application/json). Erreur de saisie : 422 / redirection avec erreurs.
 */
class FiscalYearAssessmentController extends Controller
{
    public function __construct(private readonly AnnualTaxAssessmentService $service) {}

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('create', Taxe::class);

        $data = $request->validate([
            'annee_fiscale' => ['required', 'integer'],
        ]);

        $summary = $this->service->createMissingAssessments((int) $data['annee_fiscale']);

        Log::info('Créances annuelles créées manuellement', [
            'user_id' => $request->user()?->id,
            'annee_fiscale' => $summary['annee_fiscale'],
            'creees' => $summary['creees'],
            'deja_presentes' => $summary['deja_presentes'],
        ]);

        $message = sprintf(
            'Exercice %d : %d créance(s) créée(s), %d déjà présente(s), %d opérateur(s) sans taxe applicable.',
            $summary['annee_fiscale'],
            $summary['creees'],
            $summary['deja_presentes'],
            $summary['ignorees'][AnnualTaxAssessmentService::IGNORE_AUCUNE_TAXE_APPLICABLE],
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'resume' => $summary]);
        }

        return back()->with('success', $message)->with('creances_annuelles', $summary);
    }
}
