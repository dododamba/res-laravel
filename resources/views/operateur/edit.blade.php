@extends('layouts.app')

@section('title', 'Modifier Opérateur Économique')
@section('page_title', 'Modifier Opérateur : ' . ($operateur->nom_entreprise ?? $operateur->nom_commercial))
@section('page_subtitle', 'Mise à jour des informations commerciales, fiscales et d\'effectifs')

@section('actions')
    <a href="{{ route('operateur.show', $operateur) }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-1"></i>Retour aux détails
    </a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">
    <div class="card-body">
        <form method="POST" action="{{ route('operateur.update', $operateur) }}" enctype="multipart/form-data" class="form">
            @csrf
            @method('PUT')

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-store me-2"></i>1. Identification de l'Établissement</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-6">
                        <label class="required form-label">Nom commercial / Enseigne</label>
                        <input type="text" name="nom_commercial" class="form-control form-control-solid @error('nom_commercial') is-invalid @enderror" value="{{ old('nom_commercial', $operateur->nom_commercial) }}" required />
                        @error('nom_commercial')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="required form-label">Raison sociale / Entreprise</label>
                        <input type="text" name="nom_entreprise" class="form-control form-control-solid @error('nom_entreprise') is-invalid @enderror" value="{{ old('nom_entreprise', $operateur->nom_entreprise) }}" required />
                        @error('nom_entreprise')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-6 mb-5">
                    <div class="col-md-4">
                        <label class="required form-label">Nom du Promoteur</label>
                        <input type="text" name="promoteur_nom" class="form-control form-control-solid @error('promoteur_nom') is-invalid @enderror" value="{{ old('promoteur_nom', $operateur->promoteur_nom) }}" required />
                        @error('promoteur_nom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Prénom du Promoteur</label>
                        <input type="text" name="promoteur_prenom" class="form-control form-control-solid @error('promoteur_prenom') is-invalid @enderror" value="{{ old('promoteur_prenom', $operateur->promoteur_prenom) }}" required />
                        @error('promoteur_prenom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Téléphone</label>
                        <input type="text" name="telephone" class="form-control form-control-solid" value="{{ old('telephone', $operateur->telephone) }}" />
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-6">
                        <label class="form-label">N° RCCM</label>
                        <input type="text" name="rccm" class="form-control form-control-solid @error('rccm') is-invalid @enderror" value="{{ old('rccm', $operateur->rccm) }}" />
                        @error('rccm')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">N° NIF</label>
                        <input type="text" name="nif" class="form-control form-control-solid @error('nif') is-invalid @enderror" value="{{ old('nif', $operateur->nif) }}" />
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
                            @foreach($categories as $cat)
                                <option value="{{ $cat->id }}" {{ old('categorie_id', $operateur->categorie_id) == $cat->id ? 'selected' : '' }}>{{ $cat->nom }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="required form-label">Campagne de Recensement</label>
                        <select name="campagne_id" class="form-select form-select-solid @error('campagne_id') is-invalid @enderror" required>
                            @foreach($campagnes as $camp)
                                <option value="{{ $camp->id }}" {{ old('campagne_id', $operateur->campagne_id) == $camp->id ? 'selected' : '' }}>{{ $camp->nom }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-4">
                        <label class="required form-label">Quartier</label>
                        <select name="quartier_id" class="form-select form-select-solid @error('quartier_id') is-invalid @enderror" required>
                            @foreach($quartiers as $q)
                                <option value="{{ $q->id }}" {{ old('quartier_id', $operateur->quartier_id) == $q->id ? 'selected' : '' }}>{{ $q->nom }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="required form-label">Carré</label>
                        <select name="carre_id" class="form-select form-select-solid @error('carre_id') is-invalid @enderror" required>
                            @foreach($carres as $c)
                                <option value="{{ $c->id }}" {{ old('carre_id', $operateur->carre_id) == $c->id ? 'selected' : '' }}>{{ $c->nom }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Adresse physique</label>
                        <input type="text" name="adresse" class="form-control form-control-solid" value="{{ old('adresse', $operateur->adresse) }}" />
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-users me-2"></i>3. Effectifs Salariés</h5>
                <div class="row g-6">
                    <div class="col-md-2">
                        <label class="required form-label">Total</label>
                        <input type="number" name="effectif_total" class="form-control form-control-solid @error('effectif_total') is-invalid @enderror" value="{{ old('effectif_total', $operateur->effectif_total) }}" min="0" required />
                        @error('effectif_total')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-2">
                        <label class="required form-label">Hommes</label>
                        <input type="number" name="effectif_hommes" class="form-control form-control-solid" value="{{ old('effectif_hommes', $operateur->effectif_hommes) }}" min="0" required />
                    </div>
                    <div class="col-md-2">
                        <label class="required form-label">Femmes</label>
                        <input type="number" name="effectif_femmes" class="form-control form-control-solid" value="{{ old('effectif_femmes', $operateur->effectif_femmes) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Permanents</label>
                        <input type="number" name="effectif_permanents" class="form-control form-control-solid" value="{{ old('effectif_permanents', $operateur->effectif_permanents) }}" min="0" required />
                    </div>
                    <div class="col-md-3">
                        <label class="required form-label">Temporaires</label>
                        <input type="number" name="effectif_temporaires" class="form-control form-control-solid" value="{{ old('effectif_temporaires', $operateur->effectif_temporaires) }}" min="0" required />
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-3 pt-4 border-top">
                <a href="{{ route('operateur.show', $operateur) }}" class="btn btn-light">Annuler</a>
                <button type="submit" class="btn btn-primary">Enregistrer les modifications</button>
            </div>
        </form>
    </div>
</div>
@endsection

