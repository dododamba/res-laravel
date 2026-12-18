<?php

namespace App\Http\Controllers;

use App\Enums\EntrepriseTaille;
use App\Enums\OperateurStatut;
use App\Models\Campagne;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Quartier;
use App\Rules\Telephone;
use App\Services\Census\LocationConsistency;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class OperateurController extends Controller
{
    /** Champs fichier : traités par Media Library, jamais écrits comme colonnes. */
    private const FILE_FIELDS = ['photo_commerce', 'document_commerciaux'];

    /**
     * Règles du formulaire web d'opérateur (création, ou modification si $operateur est fourni).
     * Liste blanche : seuls ces champs peuvent être écrits (BE-014).
     */
    private function rules(?Operateur $operateur = null): array
    {
        $ignore = $operateur ? ','.$operateur->id : '';

        return [
            'nom_commercial' => 'required|string|max:255',
            'nom_entreprise' => 'nullable|string|max:255',
            'promoteur_nom' => 'required|string|max:100',
            'promoteur_prenom' => 'required|string|max:100',
            'telephone' => ['nullable', 'string', new Telephone],
            'adresse' => 'nullable|string|max:255',
            'rccm' => 'nullable|string|max:50|unique:operateurs,rccm'.$ignore,
            'nif' => 'nullable|string|max:50|unique:operateurs,nif'.$ignore,
            'categorie_id' => 'required|exists:categorie_operateurs,id',
            'campagne_id' => 'required|exists:campagnes,id',
            'quartier_id' => 'required|exists:quartiers,id',
            // FORM-001 : carré facultatif, mais du quartier choisi.
            'carre_id' => ['nullable', 'exists:carres,id', function ($attribute, $value, $fail) {
                if ($message = LocationConsistency::carreError($value, request('quartier_id'))) {
                    $fail($message);
                }
            }],
            // Répartition inconnue = vide (seul le total est indispensable au calcul des taxes).
            'effectif_hommes' => 'nullable|integer|min:0',
            'effectif_femmes' => 'nullable|integer|min:0',
            'effectif_total' => 'required|integer|min:0',
            'effectif_permanents' => 'nullable|integer|min:0',
            'effectif_temporaires' => 'nullable|integer|min:0',
            'gps_latitude' => 'nullable|numeric|between:-90,90',
            'gps_longitude' => 'nullable|numeric|between:-180,180',
            'photo_commerce' => 'nullable|image|max:5120',
            'document_commerciaux' => 'nullable|file|mimes:pdf,jpeg,png|max:10240',
        ];
    }

    /**
     * Liste des fiches d'opérateurs économiques.
     */
    public function index(Request $request)
    {
        // L'isolation de sécurité d'accès Enquêteur s'applique automatiquement via le scope global !
        $query = Operateur::query()
            ->with(['categorie', 'quartier', 'carre', 'enqueteur.personne'])
            ->latest();

        // Recherche par raison sociale ou promoteur
        if ($request->filled('q')) {
            $search = $request->input('q');
            $query->where(function ($q) use ($search) {
                $q->where('nom_commercial', 'like', "%{$search}%")
                    ->orWhere('nom_entreprise', 'like', "%{$search}%")
                    ->orWhere('promoteur_nom', 'like', "%{$search}%")
                    ->orWhere('rccm', 'like', "%{$search}%");
            });
        }

        // Filtrage par quartier et statut
        if ($request->filled('quartier_id')) {
            $query->where('quartier_id', $request->input('quartier_id'));
        }
        if ($request->filled('statut')) {
            $query->where('statut', $request->input('statut'));
        }

        $operateurs = $query->paginate(15)->withQueryString();
        $quartiers = Quartier::active()->orderBy('nom')->get();

        return view('operateur.index', compact('operateurs', 'quartiers'));
    }

    /**
     * Formulaire d'ouverture d'une fiche d'opérateur économique.
     */
    public function create()
    {
        Gate::authorize('create', Operateur::class); // SEC-024
        $categories = CategorieOperateur::active()->orderBy('nom')->get();
        $campagnes = Campagne::active()->get();
        $quartiers = Quartier::active()->orderBy('nom')->get();
        $carres = Carre::active()->orderBy('nom')->get();

        return view('operateur.create', compact('categories', 'campagnes', 'quartiers', 'carres'));
    }

    /**
     * Enregistrement de l'opérateur en base de données.
     */
    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        Gate::authorize('create', [Operateur::class, $data['quartier_id'], $data['carre_id'] ?? null]); // SEC-024 : rôle + zone

        // Validation croisée des effectifs (Règles métiers Symfony d'origine)
        $total = (int) $request->input('effectif_total');
        $hommes = (int) $request->input('effectif_hommes');
        $femmes = (int) $request->input('effectif_femmes');
        $permanents = (int) $request->input('effectif_permanents');
        $temporaires = (int) $request->input('effectif_temporaires');

        if ($request->filled(['effectif_hommes', 'effectif_femmes']) && $total !== ($hommes + $femmes)) {
            return back()->withInput()->withErrors(['effectif_total' => 'L\'effectif total doit être exactement égal à la somme hommes + femmes.']);
        }
        if ($request->filled(['effectif_permanents', 'effectif_temporaires']) && $total !== ($permanents + $temporaires)) {
            return back()->withInput()->withErrors(['effectif_total' => 'L\'effectif total doit être exactement égal à la somme permanents + temporaires.']);
        }

        $operateur = DB::transaction(function () use ($request, $data) {
            $op = new Operateur;
            // BE-014 : uniquement les champs validés ; les fichiers ne sont pas des colonnes.
            $op->fill(Arr::except($data, self::FILE_FIELDS));
            // BE-014 : id et uuid sont NOT NULL et le modèle ne les génère pas (création web en échec).
            $op->id = (string) Str::uuid();
            $op->uuid = $op->id;
            $op->statut = OperateurStatut::BROUILLON;

            // Assignation automatique de la taille de l'entreprise d'après ses effectifs
            $total = (int) $request->input('effectif_total');
            if ($total < 10) {
                $op->taille = EntrepriseTaille::MICRO;
            } elseif ($total < 50) {
                $op->taille = EntrepriseTaille::PETITE;
            } elseif ($total < 250) {
                $op->taille = EntrepriseTaille::MOYENNE;
            } else {
                $op->taille = EntrepriseTaille::GRANDE;
            }

            if (auth()->user()->agent) {
                $op->enqueteur_id = auth()->user()->agent->id;
            }

            $op->save();

            // Gestion de la photo commerciale
            if ($request->hasFile('photo_commerce')) {
                $op->addMediaFromRequest('photo_commerce')
                    ->toMediaCollection('photos_commerce');
            }

            // Gestion du justificatif RCCM/Patente
            if ($request->hasFile('document_commerciaux')) {
                $op->addMediaFromRequest('document_commerciaux')
                    ->toMediaCollection('documents_commerciaux');
            }

            // Enregistrement dans la timeline
            $op->historiques()->create([
                'action' => 'creation',
                'details' => [
                    'message' => 'Création initiale de la fiche de l\'opérateur économique sur l\'interface bureau',
                    'raison_sociale' => $op->nom_commercial,
                    'promoteur' => "{$op->promoteur_prenom} {$op->promoteur_nom}",
                ],
                'user_identifier' => auth()->user()->email,
            ]);

            return $op;
        });

        return redirect()
            ->route('operateur.show', $operateur)
            ->with('success', "La fiche de l'opérateur économique '{$operateur->nom_commercial}' a été créée avec succès.");
    }

    /**
     * Visualisation d'une fiche d'opérateur économique.
     */
    public function show(Operateur $operateur)
    {
        $operateur->load(['recensement', 'categorie', 'campagne', 'quartier', 'carre', 'enqueteur.personne', 'validateur.personne', 'historiques']);

        return view('operateur.show', compact('operateur'));
    }

    /**
     * Formulaire d'édition de l'opérateur.
     */
    public function edit(Operateur $operateur)
    {
        Gate::authorize('update', $operateur); // SEC-024
        $categories = CategorieOperateur::active()->orderBy('nom')->get();
        $campagnes = Campagne::active()->get();
        $quartiers = Quartier::active()->orderBy('nom')->get();
        $carres = Carre::active()->orderBy('nom')->get();

        return view('operateur.edit', compact('operateur', 'categories', 'campagnes', 'quartiers', 'carres'));
    }

    /**
     * Enregistrement des modifications de l'opérateur.
     */
    public function update(Request $request, Operateur $operateur)
    {
        $data = $request->validate($this->rules($operateur));
        Gate::authorize('update', [$operateur, $data['quartier_id'], $data['carre_id'] ?? null]); // SEC-024 : rôle + zone + propriétaire

        $total = (int) $request->input('effectif_total');
        $hommes = (int) $request->input('effectif_hommes');
        $femmes = (int) $request->input('effectif_femmes');
        $permanents = (int) $request->input('effectif_permanents');
        $temporaires = (int) $request->input('effectif_temporaires');

        if ($request->filled(['effectif_hommes', 'effectif_femmes']) && $total !== ($hommes + $femmes)) {
            return back()->withInput()->withErrors(['effectif_total' => 'L\'effectif total doit être exactement égal à la somme hommes + femmes.']);
        }
        if ($request->filled(['effectif_permanents', 'effectif_temporaires']) && $total !== ($permanents + $temporaires)) {
            return back()->withInput()->withErrors(['effectif_total' => 'L\'effectif total doit être exactement égal à la somme permanents + temporaires.']);
        }

        DB::transaction(function () use ($request, $data, $operateur, $total) {
            $fields = Arr::except($data, self::FILE_FIELDS);
            $changes = [];
            foreach ($fields as $field => $value) {
                if ($operateur->{$field} != $value) {
                    $changes[$field] = [
                        'before' => $operateur->{$field},
                        'after' => $value,
                    ];
                }
            }

            // BE-014 : uniquement les champs validés.
            $operateur->fill($fields);

            // Recalcul de la taille de l'entreprise
            if ($total < 10) {
                $operateur->taille = EntrepriseTaille::MICRO;
            } elseif ($total < 50) {
                $operateur->taille = EntrepriseTaille::PETITE;
            } elseif ($total < 250) {
                $operateur->taille = EntrepriseTaille::MOYENNE;
            } else {
                $operateur->taille = EntrepriseTaille::GRANDE;
            }

            $operateur->save();

            if ($request->hasFile('photo_commerce')) {
                $operateur->clearMediaCollection('photos_commerce');
                $operateur->addMediaFromRequest('photo_commerce')->toMediaCollection('photos_commerce');
            }

            if ($request->hasFile('document_commerciaux')) {
                $operateur->clearMediaCollection('documents_commerciaux');
                $operateur->addMediaFromRequest('document_commerciaux')->toMediaCollection('documents_commerciaux');
            }

            if (! empty($changes)) {
                $operateur->historiques()->create([
                    'action' => 'modification',
                    'details' => [
                        'message' => 'Mise à jour des informations administratives et d\'effectifs',
                        'changes' => $changes,
                    ],
                    'user_identifier' => auth()->user()->email,
                ]);
            }
        });

        return redirect()
            ->route('operateur.show', $operateur)
            ->with('success', "La fiche de l'opérateur commercial a été mise à jour.");
    }

    /**
     * Archivage de l'opérateur (Soft Delete).
     */
    public function destroy(Operateur $operateur)
    {
        Gate::authorize('delete', $operateur); // SEC-024 : administrateurs
        $operateur->historiques()->create([
            'action' => 'archivage',
            'details' => ['message' => 'Archivage de la fiche de l\'opérateur par l\'administration'],
            'user_identifier' => auth()->user()->email,
        ]);

        $operateur->delete();

        return redirect()
            ->route('operateur.index')
            ->with('success', "La fiche de l'opérateur a été archivée.");
    }
}
