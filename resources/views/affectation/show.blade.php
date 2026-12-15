@extends('layouts.app')

@section('title', 'Affectation')
@section('page_title', 'Affectation de '.$aff->agent?->personne?->prenom.' '.$aff->agent?->personne?->nom)
@section('page_subtitle', $aff->fonction?->nom)

@section('actions')
    <a href="{{ route('affectation.index') }}" class="btn btn-sm btn-light"><i class="fas fa-arrow-left me-1"></i>Retour à la liste</a>
    @if($aff->estOuverte())
        <a href="{{ route('affectation.transfer.form', $aff) }}" class="btn btn-sm btn-primary">Transférer</a>
    @endif
@endsection

@section('content')
<div class="row g-6">
    <div class="col-xl-5">
        <div class="card card-flush shadow-sm mb-6">
            <div class="card-body">
                <dl class="row mb-0 gy-3">
                    <dt class="col-5 text-muted fw-semibold">Statut</dt><dd class="col-7">@include('affectation._etat')</dd>
                    <dt class="col-5 text-muted fw-semibold">Agent</dt>
                    <dd class="col-7">@if($aff->agent && ! $aff->agent->trashed())<a href="{{ route('agent.show', $aff->agent) }}">{{ $aff->agent->matricule }}</a>@else{{ $aff->agent?->matricule }} (archivé)@endif</dd>
                    <dt class="col-5 text-muted fw-semibold">Zone</dt><dd class="col-7">@include('affectation._zone')</dd>
                    <dt class="col-5 text-muted fw-semibold">Campagne</dt><dd class="col-7">{{ $aff->campagne?->nom ?? 'Aucune' }}</dd>
                    <dt class="col-5 text-muted fw-semibold">Début</dt><dd class="col-7">{{ $aff->date_debut?->format('d/m/Y') }}</dd>
                    <dt class="col-5 text-muted fw-semibold">Fin</dt><dd class="col-7">{{ $aff->date_fin?->format('d/m/Y') ?? 'Non fixée' }}</dd>
                    <dt class="col-5 text-muted fw-semibold">Responsable</dt><dd class="col-7">{{ $aff->responsable ?? 'Non renseigné' }}</dd>
                    <dt class="col-5 text-muted fw-semibold">Commentaire</dt><dd class="col-7">{{ $aff->motif ?? '—' }}</dd>
                    @if($aff->precedente)
                        <dt class="col-5 text-muted fw-semibold">Zone précédente</dt>
                        <dd class="col-7"><a href="{{ route('affectation.show', $aff->precedente) }}">{{ ($aff->precedente->quartier ?? $aff->precedente->carre?->quartier)?->nom ?? 'Voir' }}</a></dd>
                    @endif
                </dl>
            </div>
        </div>

        @if($aff->estOuverte())
            <div class="card card-flush shadow-sm">
                <form method="POST" class="card-body">
                    @csrf
                    <label class="fs-6 fw-semibold mb-2" for="motif">Motif</label>
                    <input id="motif" type="text" name="motif" maxlength="255" class="form-control form-control-solid mb-4" />
                    <div class="d-flex flex-wrap gap-3">
                        @if($aff->etat() === 'suspendue')
                            <button class="btn btn-sm btn-success" formaction="{{ route('affectation.action', [$aff, 'resume']) }}">Reprendre</button>
                        @else
                            <button class="btn btn-sm btn-warning" formaction="{{ route('affectation.action', [$aff, 'suspend']) }}" onclick="return confirm('Suspendre cette affectation ? L\'agent ne pourra plus envoyer de fiches dans cette zone.');">Suspendre</button>
                        @endif
                        <button class="btn btn-sm btn-danger" formaction="{{ route('affectation.action', [$aff, 'complete']) }}" onclick="return confirm('Clôturer définitivement cette affectation ?');">Clôturer</button>
                    </div>
                </form>
            </div>
        @endif
    </div>
    <div class="col-xl-7">
        <div class="card card-flush shadow-sm">
            <div class="card-header"><h3 class="card-title">Historique</h3></div>
            <div class="card-body pt-0">
                @forelse($aff->historiques as $h)
                    <div class="border-bottom py-3">
                        <div class="fw-bold">{{ $h->libelle() }}</div>
                        <div class="text-muted fs-7">{{ $h->created_at?->format('d/m/Y H:i') }} · {{ $h->user_nom ?? 'Système' }}</div>
                        @if($h->motif)<div class="fs-7">{{ $h->motif }}</div>@endif
                    </div>
                @empty
                    <p class="text-muted mb-0">Affectation créée avant la mise en place de l'historique.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
