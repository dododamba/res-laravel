@extends('layouts.app')

@section('title', 'Nouvelle affectation')
@section('page_title', 'Nouvelle affectation')
@section('page_subtitle', "L'agent ne pourra recenser que dans cette zone")

@section('actions')
    <a href="{{ route('affectation.index') }}" class="btn btn-sm btn-light"><i class="fas fa-arrow-left me-1"></i>Retour à la liste</a>
@endsection

@section('content')
<form method="POST" action="{{ route('affectation.store') }}" class="card card-flush shadow-sm">
    @csrf
    <div class="card-body">
        <div class="row g-6">
            <div class="col-md-12 fv-row">
                <label class="required fs-6 fw-semibold mb-2" for="agent_id">Agent</label>
                <select id="agent_id" name="agent_id" class="form-select form-select-solid @error('agent_id') is-invalid @enderror" required>
                    <option value="">Sélectionner un agent actif...</option>
                    @foreach($agents as $a)
                        <option value="{{ $a->id }}" @selected(old('agent_id', $agentId) === $a->id)>{{ $a->personne?->nom }} {{ $a->personne?->prenom }} — {{ $a->matricule }} ({{ $a->fonction?->nom ?? 'sans fonction' }})</option>
                    @endforeach
                </select>
                @error('agent_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            @include('affectation._champs_zone')
            <div class="col-md-3 fv-row">
                <label class="fs-6 fw-semibold mb-2" for="date_debut">Début</label>
                <input id="date_debut" type="date" name="date_debut" min="{{ now()->toDateString() }}" value="{{ old('date_debut', now()->toDateString()) }}" class="form-control form-control-solid @error('date_debut') is-invalid @enderror" />
                @error('date_debut')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-3 fv-row">
                <label class="fs-6 fw-semibold mb-2" for="date_fin">Fin (facultatif)</label>
                <input id="date_fin" type="date" name="date_fin" min="{{ now()->toDateString() }}" value="{{ old('date_fin') }}" class="form-control form-control-solid @error('date_fin') is-invalid @enderror" />
                @error('date_fin')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-12 fv-row">
                <label class="fs-6 fw-semibold mb-2" for="motif">Commentaire (facultatif)</label>
                <input id="motif" type="text" name="motif" maxlength="255" value="{{ old('motif') }}" class="form-control form-control-solid" />
            </div>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-end gap-3">
        <a href="{{ route('affectation.index') }}" class="btn btn-light">Annuler</a>
        <button type="submit" class="btn btn-primary">Enregistrer l'affectation</button>
    </div>
</form>
@endsection
