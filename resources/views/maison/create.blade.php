@extends('layouts.app')

@section('title', 'Recenser une Nouvelle Habitation')
@section('page_title', 'Saisie d\'une fiche d\'habitation')
@section('page_subtitle', 'Collecte des informations d\'habitat et d\'urbanisme (Fiche n°2)')

@section('actions')
    <a href="{{ route('maison.index') }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-2"></i>Retour à la liste
    </a>
@endsection

@section('content')
<!--begin::Main form container-->
<div class="card card-flush shadow-sm">

    <!--begin::Card Body-->
    <div class="card-body">
        <form method="POST" action="{{ route('maison.store') }}" enctype="multipart/form-data" class="form">
            @csrf

            <!-- Section 1 : Identification Cadastrale et géographie -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-5">
                    <i class="fas fa-search-location text-primary me-2"></i>1. Identification de l'Habitation
                </h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>
                
                <div class="row g-9 mb-5">
                    <!-- Numéro de Porte -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Numéro de Porte (facultatif)</label>
                        <input type="text" maxlength="50" name="numero_porte" class="form-control form-control-solid @error('numero_porte') is-invalid @enderror" value="{{ old('numero_porte') }}" />
                        @error('numero_porte')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    
                    <!-- Adresse -->
                    <div class="col-md-8 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Adresse</label>
                        <input type="text" name="adresse" class="form-control form-control-solid @error('adresse') is-invalid @enderror" value="{{ old('adresse') }}" required />
                        @error('adresse')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <div class="row g-9">
                    <!-- Référence Cadastrale -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Référence Cadastrale</label>
                        <input type="text" name="reference_cadastrale" class="form-control form-control-solid @error('reference_cadastrale') is-invalid @enderror" value="{{ old('reference_cadastrale') }}" />
                        @error('reference_cadastrale')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Quartier (FORM-001 : le carré est facultatif, le quartier ne l'est pas) -->
                    <div class="col-md-4 fv-row">
                        <label class="required fs-6 fw-semibold mb-2" for="quartier_id">Quartier</label>
                        <select id="quartier_id" name="quartier_id" class="form-select form-select-solid @error('quartier_id') is-invalid @enderror" data-control="select2" required>
                            <option value="">Sélectionner un quartier...</option>
                            @foreach($quartiers as $q)
                                <option value="{{ $q->id }}" @selected(old('quartier_id') == $q->id)>{{ $q->nom }}</option>
                            @endforeach
                        </select>
                        @error('quartier_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Carré -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Carré géographique (facultatif)</label>
                        <select name="carre_id" class="form-select form-select-solid @error('carre_id') is-invalid @enderror" data-control="select2">
                            <option value="">Sélectionner un carré...</option>
                            @foreach($carres as $carre)
                                <option value="{{ $carre->id }}" {{ old('carre_id') == $carre->id ? 'selected' : '' }}>{{ $carre->nom }}</option>
                            @endforeach
                        </select>
                        @error('carre_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Section 2 : Population Résidente Estimée -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-5">
                    <i class="fas fa-users text-primary me-2"></i>2. Population Résidente Estimée
                </h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>

                <div class="row g-9">
                    <!-- Hommes -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Nombre d'Hommes</label>
                        <input type="number" name="nombre_hommes" class="form-control form-control-solid @error('nombre_hommes') is-invalid @enderror" value="{{ old('nombre_hommes') }}" min="0" />
                        @error('nombre_hommes')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Femmes -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Nombre de Femmes</label>
                        <input type="number" name="nombre_femmes" class="form-control form-control-solid @error('nombre_femmes') is-invalid @enderror" value="{{ old('nombre_femmes') }}" min="0" />
                        @error('nombre_femmes')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Enfants -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Nombre d'Enfants</label>
                        <input type="number" name="nombre_enfants" class="form-control form-control-solid @error('nombre_enfants') is-invalid @enderror" value="{{ old('nombre_enfants') }}" min="0" />
                        @error('nombre_enfants')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Section 3 : Géolocalisation SIG -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-5">
                    <i class="fas fa-satellite text-primary me-2"></i>3. Géolocalisation SIG
                </h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>

                <div class="row g-9">
                    <!-- Latitude -->
                    <div class="col-md-6 fv-row">
                        <label class="fs-6 fw-semibold mb-2">GPS Latitude</label>
                        <input type="text" name="gps_latitude" class="form-control form-control-solid @error('gps_latitude') is-invalid @enderror" value="{{ old('gps_latitude') }}" placeholder="ex: -4.321" />
                        @error('gps_latitude')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Longitude -->
                    <div class="col-md-6 fv-row">
                        <label class="fs-6 fw-semibold mb-2">GPS Longitude</label>
                        <input type="text" name="gps_longitude" class="form-control form-control-solid @error('gps_longitude') is-invalid @enderror" value="{{ old('gps_longitude') }}" placeholder="ex: 15.301" />
                        @error('gps_longitude')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Section 4 : Pièces Justificatives (Téléversement) -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-5">
                    <i class="fas fa-paperclip text-primary me-2"></i>4. Pièces Justificatives
                </h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>

                <div class="row g-9">
                    <!-- Photo d'habitation -->
                    <div class="col-md-6 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Photo de la Façade (Max 5Mo - JPEG/PNG)</label>
                        <input type="file" name="photo" class="form-control form-control-solid @error('photo') is-invalid @enderror" accept="image/*" />
                        @error('photo')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Document de cadastre -->
                    <div class="col-md-6 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Document du Cadastre / Titre Foncier (Max 10Mo - PDF/JPEG/PNG)</label>
                        <input type="file" name="document_cadastre" class="form-control form-control-solid @error('document_cadastre') is-invalid @enderror" accept=".pdf,image/*" />
                        @error('document_cadastre')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Boutons de validation -->
            <div class="d-flex justify-content-end gap-5 pt-5">
                <a href="{{ route('maison.index') }}" class="btn btn-light">Annuler</a>
                <button type="submit" class="btn btn-success">
                    <i class="fas fa-check me-2"></i>Enregistrer l'Habitation
                </button>
            </div>
        </form>
    </div>
    <!--end::Card Body-->
</div>
<!--end::Main form container-->
@endsection
