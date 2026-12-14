@extends('layouts.app')

@section('title', 'Modifier Fiche Ménage')
@section('page_title', 'Modifier la Fiche Ménage : ' . $recensement->chef_prenom . ' ' . $recensement->chef_nom)
@section('page_subtitle', 'Mise à jour des données démographiques et de localisation')

@section('actions')
    <a href="{{ route('recensement.show', $recensement) }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-1"></i>Retour aux détails
    </a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">
    <div class="card-body">
        <form method="POST" action="{{ route('recensement.update', $recensement) }}" class="form">
            @csrf
            @method('PUT')

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-user-tie me-2"></i>1. Identification du Chef de Ménage</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-4">
                        <label class="required form-label">Nom</label>
                        <input type="text" name="chefNom" class="form-control form-control-solid @error('chefNom') is-invalid @enderror" value="{{ old('chefNom', $recensement->chef_nom) }}" required />
                        @error('chefNom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Prénom</label>
                        <input type="text" name="chefPrenom" class="form-control form-control-solid @error('chefPrenom') is-invalid @enderror" value="{{ old('chefPrenom', $recensement->chef_prenom) }}" required />
                        @error('chefPrenom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-2">
                        <label class="required form-label">Sexe</label>
                        <select name="chefSexe" class="form-select form-select-solid @error('chefSexe') is-invalid @enderror" required>
                            <option value="M" {{ old('chefSexe', $recensement->chef_sexe) == 'M' ? 'selected' : '' }}>Masculin</option>
                            <option value="F" {{ old('chefSexe', $recensement->chef_sexe) == 'F' ? 'selected' : '' }}>Féminin</option>
                        </select>
                        @error('chefSexe')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-2">
                        <label class="required form-label">Âge</label>
                        <input type="number" name="chefAge" class="form-control form-control-solid @error('chefAge') is-invalid @enderror" value="{{ old('chefAge', $recensement->chef_age) }}" min="18" max="120" required />
                        @error('chefAge')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-6">
                        <label class="required form-label">Téléphone (9 à 15 chiffres)</label>
                        <input type="text" name="chefTelephone" class="form-control form-control-solid @error('chefTelephone') is-invalid @enderror" value="{{ old('chefTelephone', $recensement->chef_telephone) }}" required />
                        @error('chefTelephone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Email</label>
                        <input type="email" name="chefEmail" class="form-control form-control-solid @error('chefEmail') is-invalid @enderror" value="{{ old('chefEmail', $recensement->chef_email) }}" />
                        @error('chefEmail')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-map-marker-alt me-2"></i>2. Localisation Géographique</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-4">
                        <label class="required form-label">Quartier</label>
                        <select name="quartier_id" class="form-select form-select-solid @error('quartier_id') is-invalid @enderror" required>
                            @foreach($quartiers as $q)
                                <option value="{{ $q->id }}" {{ old('quartier_id', $recensement->quartier_id) == $q->id ? 'selected' : '' }}>{{ $q->nom }}</option>
                            @endforeach
                        </select>
                        @error('quartier_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Carré</label>
                        <select name="carre_id" class="form-select form-select-solid @error('carre_id') is-invalid @enderror" required>
                            @foreach($carres as $c)
                                <option value="{{ $c->id }}" {{ old('carre_id', $recensement->carre_id) == $c->id ? 'selected' : '' }}>{{ $c->nom }}</option>
                            @endforeach
                        </select>
                        @error('carre_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">N° de Porte</label>
                        <input type="text" name="numeroPorte" class="form-control form-control-solid @error('numeroPorte') is-invalid @enderror" value="{{ old('numeroPorte', $recensement->numero_porte) }}" required />
                        @error('numeroPorte')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-12">
                        <label class="required form-label">Adresse physique / Repère</label>
                        <input type="text" name="adresse" class="form-control form-control-solid @error('adresse') is-invalid @enderror" value="{{ old('adresse', $recensement->adresse) }}" required />
                        @error('adresse')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-users me-2"></i>3. Composition Démographique &amp; Instruction</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-4">
                        <label class="required form-label">Total Personnes</label>
                        <input type="number" name="nombrePersonnes" class="form-control form-control-solid @error('nombrePersonnes') is-invalid @enderror" value="{{ old('nombrePersonnes', $recensement->nombre_personnes) }}" min="1" required />
                        @error('nombrePersonnes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Hommes</label>
                        <input type="number" name="nombreHommes" class="form-control form-control-solid" value="{{ old('nombreHommes', $recensement->nombre_hommes) }}" min="0" required />
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Femmes</label>
                        <input type="number" name="nombreFemmes" class="form-control form-control-solid" value="{{ old('nombreFemmes', $recensement->nombre_femmes) }}" min="0" required />
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Enfants</label>
                        <input type="number" name="nombreEnfants" class="form-control form-control-solid" value="{{ old('nombreEnfants', $recensement->nombre_enfants) }}" min="0" required />
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Jeunes</label>
                        <input type="number" name="nombreJeunes" class="form-control form-control-solid" value="{{ old('nombreJeunes', $recensement->nombre_jeunes) }}" min="0" required />
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Personnes handicapées</label>
                        <input type="number" name="nombreHandicapes" class="form-control form-control-solid" value="{{ old('nombreHandicapes', $recensement->nombre_handicapes) }}" min="0" required />
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-3">
                        <label class="required form-label">Sans instruction</label>
                        <input type="number" name="instructionAucun" class="form-control form-control-solid" value="{{ old('instructionAucun', $recensement->instruction_aucun) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Primaire</label>
                        <input type="number" name="instructionPrimaire" class="form-control form-control-solid" value="{{ old('instructionPrimaire', $recensement->instruction_primaire) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Secondaire</label>
                        <input type="number" name="instructionSecondaire" class="form-control form-control-solid" value="{{ old('instructionSecondaire', $recensement->instruction_secondaire) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Supérieur</label>
                        <input type="number" name="instructionSuperieur" class="form-control form-control-solid" value="{{ old('instructionSuperieur', $recensement->instruction_superieur) }}" min="0" required />
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-tasks me-2"></i>4. Besoins Prioritaires (1 à 3 choix)</h5>
                @php $selectedPrios = old('priorites', $recensement->priorites->pluck('id')->toArray()); @endphp
                <div class="row g-3">
                    @foreach($priorites as $prio)
                        <div class="col-md-4">
                            <label class="form-check form-check-custom form-check-solid p-3 rounded border" style="background: var(--inst-fond, #F1F3F5); border-color: var(--inst-bordure, #E2E5E9) !important;">
                                <input class="form-check-input" type="checkbox" name="priorites[]" value="{{ $prio->id }}" {{ in_array($prio->id, $selectedPrios) ? 'checked' : '' }} />
                                <span class="form-check-label fw-semibold text-gray-800 ms-2">{{ $prio->nom }}</span>
                            </label>
                        </div>
                    @endforeach
                </div>
                @error('priorites')<div class="text-danger fs-7 mt-2">{{ $message }}</div>@enderror
            </div>

            <div class="d-flex justify-content-end gap-3 pt-4 border-top">
                <a href="{{ route('recensement.show', $recensement) }}" class="btn btn-light">Annuler</a>
                <button type="submit" class="btn btn-primary">Enregistrer les modifications</button>
            </div>
        </form>
    </div>
</div>
@endsection

