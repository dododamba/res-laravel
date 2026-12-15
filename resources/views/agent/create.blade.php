@extends('layouts.app')

@section('title', 'Enregistrer un nouvel Agent')
@section('page_title', 'Enregistrer un nouvel Agent Territorial')
@section('page_subtitle', 'Création d\'une fiche d\'agent municipal et provisionnement automatique de son compte d\'accès')

@section('actions')
    <a href="{{ route('agent.index') }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-1"></i>Retour à la liste
    </a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">

    <div class="card-body">
        <form method="POST" action="{{ route('agent.store') }}" class="form">
            @csrf

            <!-- Section 1: Informations Civiles -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-user-circle text-primary me-2"></i>1. Identité Civile</h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>

                <div class="row g-9 mb-5">
                    <!-- Prénom -->
                    <div class="col-md-6 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Prénom</label>
                        <input type="text" name="prenom" class="form-control form-control-solid @error('prenom') is-invalid @enderror" value="{{ old('prenom') }}" placeholder="ex: Dominique" required />
                        @error('prenom')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Nom -->
                    <div class="col-md-6 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Nom de famille</label>
                        <input type="text" name="nom" class="form-control form-control-solid @error('nom') is-invalid @enderror" value="{{ old('nom') }}" placeholder="ex: Damba" required />
                        @error('nom')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <div class="row g-9">
                    <!-- Email Civile -->
                    <div class="col-md-6 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Adresse Email</label>
                        <input type="email" name="email" class="form-control form-control-solid @error('email') is-invalid @enderror" value="{{ old('email') }}" placeholder="ex: damba@gov.td" required />
                        @error('email')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Téléphone Principal -->
                    <div class="col-md-6 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Numéro de Téléphone principal</label>
                        <input type="text" name="telephone" class="form-control form-control-solid @error('telephone') is-invalid @enderror" value="{{ old('telephone') }}" placeholder="ex: 0612345678" required />
                        @error('telephone')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Section 2: Informations Administratives -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-briefcase text-primary me-2"></i>2. Informations Administratives & Techniques</h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>

                <div class="row g-9 mb-5">
                    <!-- Matricule -->
                    <div class="col-md-4 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Matricule Officiel</label>
                        <input type="text" name="matricule" class="form-control form-control-solid @error('matricule') is-invalid @enderror" value="{{ old('matricule') }}" placeholder="ex: AGT-2026-0001" required />
                        @error('matricule')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Fonction d'affectation -->
                    <div class="col-md-4 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Fonction d'Affectation</label>
                        <select name="fonction_id" class="form-select form-select-solid @error('fonction_id') is-invalid @enderror" data-control="select2" required>
                            <option value="">Sélectionner une fonction...</option>
                            @foreach($fonctions as $f)
                                <option value="{{ $f->id }}" {{ old('fonction_id') == $f->id ? 'selected' : '' }}>{{ $f->nom }}</option>
                            @endforeach
                        </select>
                        @error('fonction_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Sexe -->
                    <div class="col-md-4 fv-row">
                        <label class="required fs-6 fw-semibold mb-2">Sexe de l'Agent</label>
                        <select name="sexe" class="form-select form-select-solid @error('sexe') is-invalid @enderror" required>
                            <option value="">Sélectionner...</option>
                            <option value="M" {{ old('sexe') == 'M' ? 'selected' : '' }}>Masculin</option>
                            <option value="F" {{ old('sexe') == 'F' ? 'selected' : '' }}>Féminin</option>
                        </select>
                        @error('sexe')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <div class="row g-9 mb-5">
                    <!-- CNI -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Numéro CNI / Passeport</label>
                        <input type="text" name="cni" class="form-control form-control-solid @error('cni') is-invalid @enderror" value="{{ old('cni') }}" placeholder="CNI ou Réf d'identité" />
                        @error('cni')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Date de Naissance -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Date de Naissance</label>
                        <input type="date" name="date_naissance" class="form-control form-control-solid @error('date_naissance') is-invalid @enderror" value="{{ old('date_naissance') }}" />
                        @error('date_naissance')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Lieu de Naissance -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Lieu de Naissance</label>
                        <input type="text" name="lieu_naissance" class="form-control form-control-solid @error('lieu_naissance') is-invalid @enderror" value="{{ old('lieu_naissance') }}" placeholder="ex: N'Djamena" />
                        @error('lieu_naissance')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <div class="row g-9">
                    <!-- Nationalité -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Nationalité</label>
                        <input type="text" name="nationalite" class="form-control form-control-solid @error('nationalite') is-invalid @enderror" value="{{ old('nationalite', 'Tchadienne') }}" />
                        @error('nationalite')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Téléphone Secondaire -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Téléphone Secondaire</label>
                        <input type="text" name="telephone_secondaire" class="form-control form-control-solid @error('telephone_secondaire') is-invalid @enderror" value="{{ old('telephone_secondaire') }}" placeholder="ex: 0622334455" />
                        @error('telephone_secondaire')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <!-- Profession précédente -->
                    <div class="col-md-4 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Profession</label>
                        <input type="text" name="profession" class="form-control form-control-solid @error('profession') is-invalid @enderror" value="{{ old('profession') }}" placeholder="ex: Cartographe, Enquêteur..." />
                        @error('profession')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <div class="row g-9 mt-1">
                    <!-- Adresse physique -->
                    <div class="col-md-12 fv-row">
                        <label class="fs-6 fw-semibold mb-2">Adresse de résidence</label>
                        <input type="text" name="adresse" class="form-control form-control-solid @error('adresse') is-invalid @enderror" value="{{ old('adresse') }}" placeholder="ex: Quartier Sabangali, Avenue Charles de Gaulle..." />
                        @error('adresse')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Affectation initiale (AFF-001) -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-map-marked-alt text-primary me-2"></i>Zone de travail</h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>
                <label class="fs-6 fw-semibold mb-2" for="quartier_id">Quartier d'affectation</label>
                <select id="quartier_id" name="quartier_id" class="form-select form-select-solid @error('quartier_id') is-invalid @enderror">
                    <option value="">Affecter plus tard</option>
                    @foreach($quartiers as $q)
                        <option value="{{ $q->id }}" @selected(old('quartier_id') === $q->id)>{{ $q->nom }}</option>
                    @endforeach
                </select>
                @error('quartier_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="text-muted fs-7 mt-2">Sans affectation active, l'agent peut se connecter mais ne peut pas recenser.</div>
            </div>

            <!-- Section 3: Notes & Observations -->
            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-sticky-note text-primary me-2"></i>3. Observations terrain & Détails RH</h5>
                <div class="separator separator-dashed border-primary opacity-25 mb-5"></div>

                <div class="fv-row">
                    <label class="fs-6 fw-semibold mb-2">Observations / Remarques</label>
                    <textarea name="observations" class="form-control form-control-solid @error('observations') is-invalid @enderror" rows="3" placeholder="Saisissez des remarques internes, annotations RH ou de recrutement...">{{ old('observations') }}</textarea>
                    @error('observations')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
            </div>

            <div class="d-flex justify-content-end gap-5">
                <a href="{{ route('agent.index') }}" class="btn btn-light">Annuler</a>
                <button type="submit" class="btn btn-success">
                    <i class="fas fa-check me-1"></i>Enregistrer l'Agent
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
