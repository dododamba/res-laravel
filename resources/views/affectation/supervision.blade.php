@extends('layouts.app')

@section('title', 'Agents par quartier')
@section('page_title', 'Agents par quartier')
@section('page_subtitle', 'Affectations en cours, suspendues et à venir')

@section('actions')
    <a href="{{ route('affectation.index') }}" class="btn btn-sm btn-light">Toutes les affectations</a>
    <a href="{{ route('affectation.create') }}" class="btn btn-sm btn-primary"><i class="fas fa-plus me-2"></i>Nouvelle affectation</a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">
    <div class="card-body table-responsive">
        <table class="table align-top table-row-dashed fs-6 gy-4">
            <thead>
                <tr class="text-start text-muted fw-bold fs-7 text-uppercase"><th>Quartier</th><th>Agents</th><th>Actives</th><th>Suspendues</th><th>À venir</th><th>Équipe</th></tr>
            </thead>
            <tbody class="fw-semibold">
                @forelse($lignes as $l)
                    <tr>
                        <td><a class="fw-bold text-gray-900 text-hover-primary" href="{{ route('affectation.index', ['quartier_id' => $l->quartier->id]) }}">{{ $l->quartier->nom }}</a></td>
                        <td>{{ $l->agents }}</td><td>{{ $l->actives }}</td><td>{{ $l->suspendues }}</td><td>{{ $l->futures }}</td>
                        <td>
                            @forelse($l->affectations as $aff)
                                <div class="mb-2">
                                    <a href="{{ route('affectation.show', $aff) }}">{{ $aff->agent->personne?->prenom }} {{ $aff->agent->personne?->nom }}</a>
                                    <span class="text-muted fs-8">{{ $aff->fonction?->nom }} · {{ $aff->carre ? 'Carré '.$aff->carre->nom : 'Tout le quartier' }}</span>
                                    @include('affectation._etat')
                                </div>
                            @empty
                                <span class="text-danger">Aucun agent affecté</span>
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-10">Aucun quartier dans votre périmètre.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
