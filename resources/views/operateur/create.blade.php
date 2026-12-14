@extends('layouts.app')

@section('title', 'Nouvel Opérateur Économique')
@section('page_title', 'Saisie d\'un Opérateur Économique')
@section('page_subtitle', 'Enregistrement d\'un commerce, établissement artisanal ou entreprise contribuable')

@section('actions')
    <a href="{{ route('operateur.index') }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-1"></i>Retour à la liste
    </a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">
    <div class="card-body">
        <form method="POST" action="{{ route('operateur.store') }}" enctype="multipart/form-data" class="form">
            @csrf

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-store me-2"></i>1. Identification de l'Établissement</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-6">
                        <label class="required form-label">Nom commercial / Enseigne</label>
                        <input type="text" name="nom_commercial" class="form-control form-control-solid @error('nom_commercial') is-invalid @enderror" value="{{ old('nom_commercial') }}" required />
                        @error('nom_commercial')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="required form-label">Raison sociale / Entreprise</label>
                        <input type="text" name="nom_entreprise" class="form-control form-control-solid @error('nom_entreprise') is-invalid @enderror" value="{{ old('nom_entreprise') }}" required />
                        @error('nom_entreprise')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-6 mb-5">
                    <div class="col-md-4">
                        <label class="required form-label">Nom du Promoteur</label>
                        <input type="text" name="promoteur_nom" class="form-control form-control-solid @error('promoteur_nom') is-invalid @enderror" value="{{ old('promoteur_nom') }}" required />
                        @error('promoteur_nom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Prénom du Promoteur</label>
                        <input type="text" name="promoteur_prenom" class="form-control form-control-solid @error('promoteur_prenom') is-invalid @enderror" value="{{ old('promoteur_prenom') }}" required />
                        @error('promoteur_prenom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Téléphone</label>
                        <input type="text" name="telephone" class="form-control form-control-solid" value="{{ old('telephone') }}" />
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-6">
                        <label class="form-label">N° RCCM</label>
                        <input type="text" name="rccm" class="form-control form-control-solid @error('rccm') is-invalid @enderror" value="{{ old('rccm') }}" />
                        @error('rccm')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">N° NIF</label>
                        <input type="text" name="nif" class="form-control form-control-solid @error('nif') is-invalid @enderror" value="{{ old('nif') }}" />
                        @error('nif')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-map-marked-alt me-2"></i>2. Rattachement &amp; Localisation</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-6">
                        <label class="required form-label">Catégorie d'Opérateur</label>
                        <select name="categorie_id" class="form-select form-select-solid @error('categorie_id') is-invalid @enderror" required>
                            <option value="">Sélectionner une catégorie...</option>
                            @foreach($categories as $cat)
                                <option value="{{ $cat->id }}" {{ old('categorie_id') == $cat->id ? 'selected' : '' }}>{{ $cat->nom }}</option>
                            @endforeach
                        </select>
                        @error('categorie_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="required form-label">Campagne de Recensement</label>
                        <select name="campagne_id" class="form-select form-select-solid @error('campagne_id') is-invalid @enderror" required>
                            <option value="">Sélectionner une campagne...</option>
                            @foreach($campagnes as $camp)
                                <option value="{{ $camp->id }}" {{ old('campagne_id') == $camp->id ? 'selected' : '' }}>{{ $camp->nom }}</option>
                            @endforeach
                        </select>
                        @error('campagne_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-4">
                        <label class="required form-label">Quartier</label>
                        <select name="quartier_id" class="form-select form-select-solid @error('quartier_id') is-invalid @enderror" required>
                            <option value="">Sélectionner un quartier...</option>
                            @foreach($quartiers as $q)
                                <option value="{{ $q->id }}" {{ old('quartier_id') == $q->id ? 'selected' : '' }}>{{ $q->nom }}</option>
                            @endforeach
                        </select>
                        @error('quartier_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Carré</label>
                        <select name="carre_id" class="form-select form-select-solid @error('carre_id') is-invalid @enderror" required>
                            <option value="">Sélectionner un carré...</option>
                            @foreach($carres as $c)
                                <option value="{{ $c->id }}" {{ old('carre_id') == $c->id ? 'selected' : '' }}>{{ $c->nom }}</option>
                            @endforeach
                        </select>
                        @error('carre_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Adresse physique</label>
                        <input type="text" name="adresse" class="form-control form-control-solid" value="{{ old('adresse') }}" />
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-users me-2"></i>3. Effectifs Salariés</h5>
                <div class="row g-6">
                    <div class="col-md-2">
                        <label class="required form-label">Total</label>
                        <input type="number" name="effectif_total" class="form-control form-control-solid @error('effectif_total') is-invalid @enderror" value="{{ old('effectif_total', 1) }}" min="0" required />
                        @error('effectif_total')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-2">
                        <label class="required form-label">Hommes</label>
                        <input type="number" name="effectif_hommes" class="form-control form-control-solid" value="{{ old('effectif_hommes', 1) }}" min="0" required />
                    </div>
                    <div class="col-md-2">
                        <label class="required form-label">Femmes</label>
                        <input type="number" name="effectif_femmes" class="form-control form-control-solid" value="{{ old('effectif_femmes', 0) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Permanents</label>
                        <input type="number" name="effectif_permanents" class="form-control form-control-solid" value="{{ old('effectif_permanents', 1) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Temporaires</label>
                        <input type="number" name="effectif_temporaires" class="form-control form-control-solid" value="{{ old('effectif_temporaires', 0) }}" min="0" required />
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-3 pt-4 border-top">
                <a href="{{ route('operateur.index') }}" class="btn btn-light">Annuler</a>
                <button type="submit" class="btn btn-primary">Enregistrer l'opérateur</button>
            </div>
        </form>
    </div>
</div>
@endsection

