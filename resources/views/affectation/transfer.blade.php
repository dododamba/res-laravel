@extends('layouts.app')

@section('title', 'Transférer un agent')
@section('page_title', 'Transférer un agent')
@section('page_subtitle', "L'affectation actuelle sera clôturée et conservée dans l'historique")

@section('actions')
    <a href="{{ route('affectation.show', $aff) }}" class="btn btn-sm btn-light"><i class="fas fa-arrow-left me-1"></i>Retour</a>
@endsection

@section('content')
<form method="POST" action="{{ route('affectation.transfer', $aff) }}" class="card card-flush shadow-sm" onsubmit="return confirm('Confirmer le transfert de cet agent ?');">
    @csrf
    <div class="card-body">
        <div class="row g-6">
            <div class="col-md-6"><div class="text-muted fs-7">Agent</div><div class="fw-bold fs-5">{{ $aff->agent?->personne?->prenom }} {{ $aff->agent?->personne?->nom }}</div></div>
            <div class="col-md-6"><div class="text-muted fs-7">Zone actuelle</div>@include('affectation._zone')</div>
            @include('affectation._champs_zone', ['titreQuartier' => 'Nouveau quartier'])
            <div class="col-md-6 fv-row">
                <label class="fs-6 fw-semibold mb-2" for="date_effet">Date d'effet</label>
                <input id="date_effet" type="date" name="date_effet" min="{{ now()->toDateString() }}" value="{{ old('date_effet', now()->toDateString()) }}" class="form-control form-control-solid @error('date_debut') is-invalid @enderror" />
                @error('date_debut')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-12 fv-row">
                <label class="fs-6 fw-semibold mb-2" for="motif">Motif</label>
                <input id="motif" type="text" name="motif" maxlength="255" value="{{ old('motif') }}" class="form-control form-control-solid" />
            </div>
        </div>
        <div class="alert alert-warning text-gray-900 mt-6 mb-0">
            Avant un transfert immédiat, demandez à l'agent de synchroniser sa tablette : les fiches de l'ancienne zone envoyées après la date d'effet seront refusées (elles restent sur son appareil). Choisissez sinon une date d'effet à venir.
        </div>
    </div>
    <div class="card-footer d-flex justify-content-end gap-3">
        <a href="{{ route('affectation.show', $aff) }}" class="btn btn-light">Annuler</a>
        <button type="submit" class="btn btn-primary">Transférer l'agent</button>
    </div>
</form>
@endsection
