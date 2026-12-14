@extends('layouts.app')

@section('title', 'Nouveau Compte Utilisateur')
@section('page_title', 'Création d\'un Compte Utilisateur')
@section('page_subtitle', 'Ouverture d\'un accès Back-Office ou Agent et attribution des rôles RBAC')

@section('actions')
    <a href="{{ route('user.index') }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-1"></i>Retour à la liste
    </a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">
    <div class="card-body">
        <form method="POST" action="{{ route('user.store') }}" class="form">
            @csrf

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-user me-2"></i>1. Identité du titulaire</h5>
                <div class="row g-6">
                    <div class="col-md-6">
                        <label class="required form-label">Prénom</label>
                        <input type="text" name="firstname" class="form-control form-control-solid @error('firstname') is-invalid @enderror" value="{{ old('firstname') }}" required />
                        @error('firstname')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="required form-label">Nom de famille</label>
                        <input type="text" name="lastname" class="form-control form-control-solid @error('lastname') is-invalid @enderror" value="{{ old('lastname') }}" required />
                        @error('lastname')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-envelope me-2"></i>2. Coordonnées &amp; Statut</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-6">
                        <label class="required form-label">Adresse Email</label>
                        <input type="email" name="email" class="form-control form-control-solid @error('email') is-invalid @enderror" value="{{ old('email') }}" required />
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Téléphone</label>
                        <input type="text" name="telephone" class="form-control form-control-solid @error('telephone') is-invalid @enderror" value="{{ old('telephone') }}" />
                        @error('telephone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-6">
                    <div class="col-md-6">
                        <label class="required form-label">Statut du Compte</label>
                        <select name="status" class="form-select form-select-solid @error('status') is-invalid @enderror" required>
                            <option value="active" {{ old('status', 'active') == 'active' ? 'selected' : '' }}>Actif / Opérationnel</option>
                            <option value="pending" {{ old('status') == 'pending' ? 'selected' : '' }}>En attente</option>
                            <option value="suspended" {{ old('status') == 'suspended' ? 'selected' : '' }}>Suspendu</option>
                        </select>
                        @error('status')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6 d-flex align-items-center pt-6">
                        <input type="hidden" name="is_active" value="0">
                        <div class="form-check form-check-solid form-switch form-check-custom">
                            <input class="form-check-input w-45px h-30px" type="checkbox" name="is_active" value="1" id="create_is_active" {{ old('is_active', 1) ? 'checked' : '' }} />
                            <label class="form-check-label fw-bold text-gray-800 fs-7 ms-3" for="create_is_active">Compte activé</label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mb-8">
                <h5 class="text-primary fw-bold mb-4"><i class="fas fa-lock me-2"></i>3. Sécurité &amp; Rôles RBAC</h5>
                <div class="row g-6 mb-5">
                    <div class="col-md-6">
                        <label class="required form-label">Mot de passe (min. 8 caractères)</label>
                        <input type="password" name="password" class="form-control form-control-solid @error('password') is-invalid @enderror" required />
                        @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="required form-label">Confirmer le mot de passe</label>
                        <input type="password" name="password_confirmation" class="form-control form-control-solid" required />
                    </div>
                </div>

                <div>
                    <label class="required form-label mb-3">Rôles attribués</label>
                    <div class="row g-3">
                        @foreach($roles as $role)
                            <div class="col-md-4">
                                <label class="form-check form-check-custom form-check-solid p-3 rounded border" style="background: var(--inst-fond, #F1F3F5); border-color: var(--inst-bordure, #E2E5E9) !important;">
                                    <input class="form-check-input" type="checkbox" name="roles[]" value="{{ $role->id }}" {{ in_array($role->id, old('roles', [])) ? 'checked' : '' }} />
                                    <span class="form-check-label fw-bold text-gray-800 ms-2">{{ $role->name }}</span>
                                </label>
                            </div>
                        @endforeach
                    </div>
                    @error('roles')<div class="text-danger fs-7 mt-2">{{ $message }}</div>@enderror
                </div>
            </div>

            <div class="d-flex justify-content-end gap-3 pt-4 border-top">
                <a href="{{ route('user.index') }}" class="btn btn-light">Annuler</a>
                <button type="submit" class="btn btn-primary">Créer le compte</button>
            </div>
        </form>
    </div>
</div>
@endsection
