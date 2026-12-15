@extends('layouts.app')

@section('title', 'Affectations des agents')
@section('page_title', 'Affectations des agents')
@section('page_subtitle', 'Qui travaille où, et pendant quelle période')

@section('actions')
    <a href="{{ route('affectation.supervision') }}" class="btn btn-sm btn-light">Vue par quartier</a>
    <a href="{{ route('affectation.create') }}" class="btn btn-sm btn-primary"><i class="fas fa-plus me-2"></i>Nouvelle affectation</a>
@endsection

@section('content')
<div class="card card-flush shadow-sm mb-6">
    <div class="card-body py-5">
        <form method="GET" action="{{ route('affectation.index') }}" class="row g-4 align-items-end">
            <div class="col-md-3">
                <label class="form-label fs-7 fw-semibold" for="f_q">Agent</label>
                <input id="f_q" type="text" name="q" value="{{ request('q') }}" class="form-control form-control-solid" placeholder="Nom ou matricule" />
            </div>
            <div class="col-md-2">
                <label class="form-label fs-7 fw-semibold" for="f_quartier">Quartier</label>
                <select id="f_quartier" name="quartier_id" class="form-select form-select-solid">
                    <option value="">Tous</option>
                    @foreach($quartiers as $q)<option value="{{ $q->id }}" @selected(request('quartier_id') === $q->id)>{{ $q->nom }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label fs-7 fw-semibold" for="f_campagne">Campagne</label>
                <select id="f_campagne" name="campagne_id" class="form-select form-select-solid">
                    <option value="">Toutes</option>
                    @foreach($campagnes as $c)<option value="{{ $c->id }}" @selected(request('campagne_id') === $c->id)>{{ $c->nom }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label fs-7 fw-semibold" for="f_etat">Statut</label>
                <select id="f_etat" name="etat" class="form-select form-select-solid">
                    <option value="">Tous</option>
                    @foreach(\App\Models\Affectation::ETATS as $k => $l)<option value="{{ $k }}" @selected(request('etat') === $k)>{{ $l }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100">Filtrer</button>
                @if(request()->anyFilled(['q', 'quartier_id', 'campagne_id', 'etat']))<a href="{{ route('affectation.index') }}" class="btn btn-light w-100">Effacer</a>@endif
            </div>
        </form>
    </div>
</div>

<div class="card card-flush shadow-sm">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle table-row-dashed fs-6 gy-4">
                <thead>
                    <tr class="text-start text-muted fw-bold fs-7 text-uppercase">
                        <th>Agent</th><th>Zone</th><th>Campagne</th><th>Période</th><th>Responsable</th><th>Statut</th><th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody class="text-gray-600 fw-semibold">
                    @forelse($affectations as $aff)
                        <tr>
                            <td>
                                <span class="text-gray-900 fw-bold">{{ $aff->agent?->personne?->prenom }} {{ $aff->agent?->personne?->nom }}</span>
                                <span class="text-muted fs-8 d-block">{{ $aff->agent?->matricule }}</span>
                            </td>
                            <td>@include('affectation._zone')</td>
                            <td>{{ $aff->campagne?->nom ?? '—' }}</td>
                            <td>Du {{ $aff->date_debut?->format('d/m/Y') }}<span class="d-block fs-8">{{ $aff->date_fin ? 'au '.$aff->date_fin->format('d/m/Y') : 'sans date de fin' }}</span></td>
                            <td>{{ $aff->responsable ?? 'Non renseigné' }}</td>
                            <td>@include('affectation._etat')</td>
                            <td class="text-end"><a href="{{ route('affectation.show', $aff) }}" class="btn btn-sm btn-light">Ouvrir</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-10">Aucune affectation ne correspond.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-end mt-5">{{ $affectations->links() }}</div>
    </div>
</div>
@endsection
