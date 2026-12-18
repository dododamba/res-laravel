@extends('layouts.app')

@section('title', 'Détails Ménage - ' . $recensement->chef_prenom . ' ' . $recensement->chef_nom)
@section('page_title', 'Fiche Ménage : ' . $recensement->chef_prenom . ' ' . $recensement->chef_nom)
@section('page_subtitle', 'Consultation des données démographiques et de localisation')

@section('actions')
    <a href="{{ route('recensement.index') }}" class="btn btn-sm btn-light me-2">
        <i class="fas fa-arrow-left me-1"></i>Retour
    </a>
    @can('can', 'RECENSEMENT_EDIT')
        <a href="{{ route('recensement.edit', $recensement) }}" class="btn btn-sm btn-primary">
            <i class="fas fa-pencil-alt me-1"></i>Modifier
        </a>
    @endcan
@endsection

@section('content')
<div class="row g-5 g-xl-10">
    <div class="col-xl-6">
        <div class="card card-flush shadow-sm mb-5">
            <div class="card-header pt-5">
                <h3 class="card-title fw-bold text-gray-900">Chef de Ménage &amp; Localisation</h3>
                <div class="card-toolbar">
                    <span class="badge {{ $recensement->statut->badgeClass() }} fs-7 fw-bold">{{ $recensement->statut->label() }}</span>
                </div>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between py-2 border-bottom">
                    <span class="text-muted">Nom complet</span>
                    <span class="fw-bold text-gray-900">{{ $recensement->chef_prenom }} {{ $recensement->chef_nom }}</span>
                </div>
                <div class="d-flex justify-content-between py-2 border-bottom">
                    <span class="text-muted">Sexe / Âge</span>
                    <span class="fw-bold text-gray-900">{{ $recensement->chef_sexe }} — {{ $recensement->chef_age }} ans</span>
                </div>
                <div class="d-flex justify-content-between py-2 border-bottom">
                    <span class="text-muted">Téléphone</span>
                    <span class="fw-bold text-gray-900">{{ $recensement->chef_telephone }}</span>
                </div>
                <div class="d-flex justify-content-between py-2 border-bottom">
                    <span class="text-muted">Quartier / Carré</span>
                    <span class="fw-bold text-gray-900">{{ $recensement->quartier?->nom ?? '-' }} / {{ $recensement->carre?->nom ?? '-' }}</span>
                </div>
                <div class="d-flex justify-content-between py-2">
                    <span class="text-muted">Adresse / Porte</span>
                    <span class="fw-bold text-gray-900">{{ $recensement->adresse ?: 'Non renseignée' }} ({{ $recensement->numero_porte ? 'Porte '.$recensement->numero_porte : 'sans numéro de porte' }})</span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card card-flush shadow-sm mb-5">
            <div class="card-header pt-5">
                <h3 class="card-title fw-bold text-gray-900">Composition du Foyer</h3>
            </div>
            <div class="card-body">
                <div class="row g-4">
                    <div class="col-4">
                        <div class="p-3 rounded text-center" style="background: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <span class="text-muted fs-8 d-block">TOTAL</span>
                            <span class="fs-2hx fw-bolder text-primary">{{ $recensement->nombre_personnes }}</span>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="p-3 rounded text-center" style="background: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <span class="text-muted fs-8 d-block">HOMMES</span>
                            <span class="fs-2hx fw-bolder text-gray-900">{{ $recensement->nombre_hommes }}</span>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="p-3 rounded text-center" style="background: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <span class="text-muted fs-8 d-block">FEMMES</span>
                            <span class="fs-2hx fw-bolder text-gray-900">{{ $recensement->nombre_femmes }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
