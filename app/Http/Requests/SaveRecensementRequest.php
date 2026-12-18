<?php

namespace App\Http\Requests;

use App\Rules\Telephone;
use App\Services\Census\LocationConsistency;
use Illuminate\Foundation\Http\FormRequest;

class SaveRecensementRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Seuls les enquêteurs et les admins ont l'autorisation de soumettre un recensement
        return auth()->check() && auth()->user()->hasRole([
            'ROLE_ENQUETEUR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN', 
            'Enquêteur', 'Administrateur', 'Super Administrateur',
            'enqueteur', 'administrateur'
        ]);
    }

    public function rules(): array
    {
        return [
            // Identifiants
            'uuid' => 'nullable|string|size:36',
            'nom_recensement' => 'nullable|string|max:255',

            // Chef de Ménage
            'chefNom' => 'required|string|max:100',
            'chefPrenom' => 'required|string|max:100',
            'chefSexe' => 'required|string|in:M,F',
            // FORM-001 : facultatifs ; contrôlés seulement s'ils sont renseignés.
            'chefAge' => 'nullable|integer|min:18|max:120',
            'chefTelephone' => ['nullable', 'string', new Telephone],
            'chefEmail' => 'nullable|email|max:255',

            // Localisation Géographique
            'quartier_id' => 'required|exists:quartiers,id',
            'carre_id' => 'nullable|exists:carres,id',
            'secteur_id' => 'nullable|exists:secteurs,id',
            'avenue_id' => 'nullable|exists:avenues,id',
            'numeroPorte' => 'nullable|string|max:50',
            'adresse' => 'required|string|max:255',

            // Démographie & Composition (vide = inconnu, jamais 0 par défaut : DEC-019)
            'nombrePersonnes' => 'nullable|integer|min:1',
            'nombreHommes' => 'nullable|integer|min:0',
            'nombreFemmes' => 'nullable|integer|min:0',
            'nombreEnfants' => 'nullable|integer|min:0',
            'nombreJeunes' => 'nullable|integer|min:0',
            'nombreHandicapes' => 'nullable|integer|min:0',

            // Niveaux d'instruction
            'instructionAucun' => 'nullable|integer|min:0',
            'instructionPrimaire' => 'nullable|integer|min:0',
            'instructionSecondaire' => 'nullable|integer|min:0',
            'instructionSuperieur' => 'nullable|integer|min:0',

            // Besoins Prioritaires (Relation ManyToMany)
            'priorites' => 'nullable|array|max:3',
            'priorites.*' => 'exists:besoins_prioritaires,id',

            // GPS
            'gpsLatitude' => 'nullable|numeric|between:-90,90',
            'gpsLongitude' => 'nullable|numeric|between:-180,180',
        ];
    }

    /**
     * Validation métier stricte (remplacement de validateBusinessRules() du RecensementService)
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            $data = $this->all();

            // FORM-001 : carré et secteur facultatifs, mais cohérents avec le quartier.
            $id = fn (string $key) => is_scalar($data[$key] ?? null) ? (string) $data[$key] : null;
            if ($message = LocationConsistency::carreError($id('carre_id'), $id('quartier_id'))) {
                $validator->errors()->add('carre_id', $message);
            }
            if ($message = LocationConsistency::secteurError($id('secteur_id'), $id('carre_id'), $id('quartier_id'))) {
                $validator->errors()->add('secteur_id', $message);
            }

            // Les compteurs sont facultatifs : une règle ne s'applique que si ses valeurs sont renseignées.
            $count = fn (string $key) => is_numeric($data[$key] ?? null) ? (int) $data[$key] : null;

            // Règle 1 : Cohérence Démographique (Total = Hommes + Femmes)
            $total = $count('nombrePersonnes');
            $hommes = $count('nombreHommes');
            $femmes = $count('nombreFemmes');

            if ($total !== null && $hommes !== null && $femmes !== null && $total !== ($hommes + $femmes)) {
                $validator->errors()->add('nombrePersonnes', 'Le nombre total de personnes doit être exactement égal à la somme des hommes et des femmes.');
            }

            // Règle 2 : Cohérence des enfants et jeunes
            $enfants = $count('nombreEnfants');
            $jeunes = $count('nombreJeunes');
            $handicapes = $count('nombreHandicapes');

            if ($total !== null && $enfants > $total) {
                $validator->errors()->add('nombreEnfants', "Le nombre d'enfants ne peut pas dépasser le nombre total de personnes du ménage.");
            }
            if ($total !== null && $jeunes > $total) {
                $validator->errors()->add('nombreJeunes', "Le nombre de jeunes ne peut pas dépasser le nombre total de personnes du ménage.");
            }
            if ($total !== null && $handicapes > $total) {
                $validator->errors()->add('nombreHandicapes', "Le nombre de personnes handicapées ne peut pas dépasser le nombre total de personnes.");
            }
        });
    }

    public function messages(): array
    {
        return [
            'chefNom.required' => 'Le nom du chef de ménage est obligatoire.',
            'priorites.max' => 'Vous pouvez sélectionner au maximum 3 besoins prioritaires.',
        ];
    }
}
