@extends('layouts.app')

@section('title', 'Centre de pilotage communal')
@section('page_title', 'Centre de pilotage communal')
@section('page_subtitle', 'Supervision territoriale autour des 4 piliers — Mairie du 3ᵉ Arrondissement')

@section('content')
<!--begin::Row - Les 4 Piliers Métier de la Commune-->
<div class="row g-5 g-xl-8 mb-6">
    <!-- Pilier 01 : Habitat (Bleu) -->
    <div class="col-6 col-md-3">
        <a href="{{ route('maison.index') }}" class="card card-flush shadow-sm h-100 text-decoration-none" style="border-top: 3px solid var(--pillar-habitat, #1D4ED8) !important;">
            <div class="card-body d-flex flex-column justify-content-between p-5">
                <div class="d-flex justify-content-between align-items-center mb-3 gap-2">
                    <span class="fs-7 fw-bold text-uppercase" style="color: var(--pillar-habitat, #1D4ED8);">01 • Habitat</span>
                    <div class="symbol symbol-35px symbol-circle" style="background-color: var(--pillar-habitat-bg, rgba(29, 78, 216, 0.1));">
                        <span class="symbol-label" style="background: transparent !important;">
                            <i class="fas fa-home fs-5" style="color: var(--pillar-habitat, #1D4ED8);"></i>
                        </span>
                    </div>
                </div>
                <div class="d-flex flex-column">
                    <span class="fs-2hx fw-bold text-gray-900 lh-1 ls-n2 tabular-nums">{{ number_format($stats['total_habitations']) }}</span>
                    <span class="text-muted fs-8 mt-2">Parcelles &amp; bâtiments recensés</span>
                </div>
            </div>
        </a>
    </div>

    <!-- Pilier 02 : Ménages & Population (Jaune / Or) -->
    <div class="col-6 col-md-3">
        <a href="{{ route('recensement.index') }}" class="card card-flush shadow-sm h-100 text-decoration-none" style="border-top: 3px solid var(--pillar-menages, #B45309) !important;">
            <div class="card-body d-flex flex-column justify-content-between p-5">
                <div class="d-flex justify-content-between align-items-center mb-3 gap-2">
                    <span class="fs-7 fw-bold text-uppercase" style="color: var(--pillar-menages, #B45309);">02 • Ménages</span>
                    <div class="symbol symbol-35px symbol-circle" style="background-color: var(--pillar-menages-bg, rgba(242, 194, 0, 0.18));">
                        <span class="symbol-label" style="background: transparent !important;">
                            <i class="fas fa-users fs-5" style="color: var(--pillar-menages, #B45309);"></i>
                        </span>
                    </div>
                </div>
                <div class="d-flex flex-column">
                    <span class="fs-2hx fw-bold text-gray-900 lh-1 ls-n2 tabular-nums">{{ number_format($stats['total_menages']) }}</span>
                    <span class="text-muted fs-8 mt-2 tabular-nums">{{ number_format($stats['total_population']) }} habitants ({{ $stats['homme_ratio'] }}% H / {{ $stats['femme_ratio'] }}% F)</span>
                </div>
            </div>
        </a>
    </div>

    <!-- Pilier 03 : Opérateurs Économiques (Rouge) -->
    <div class="col-6 col-md-3">
        <a href="{{ route('operateur.index') }}" class="card card-flush shadow-sm h-100 text-decoration-none" style="border-top: 3px solid var(--pillar-operateurs, #D64545) !important;">
            <div class="card-body d-flex flex-column justify-content-between p-5">
                <div class="d-flex justify-content-between align-items-center mb-3 gap-2">
                    <span class="fs-7 fw-bold text-uppercase" style="color: var(--pillar-operateurs, #D64545);">03 • Opérateurs</span>
                    <div class="symbol symbol-35px symbol-circle" style="background-color: var(--pillar-operateurs-bg, rgba(214, 69, 69, 0.1));">
                        <span class="symbol-label" style="background: transparent !important;">
                            <i class="fas fa-store fs-5" style="color: var(--pillar-operateurs, #D64545);"></i>
                        </span>
                    </div>
                </div>
                <div class="d-flex flex-column">
                    <span class="fs-2hx fw-bold text-gray-900 lh-1 ls-n2 tabular-nums">{{ number_format($stats['total_entreprises']) }}</span>
                    <span class="text-muted fs-8 mt-2">Commerces &amp; activités économiques</span>
                </div>
            </div>
        </a>
    </div>

    <!-- Pilier 04 : Taxes & Fiscalité (Émeraude — séparé de la collecte démographique) -->
    <div class="col-6 col-md-3">
        <a href="{{ route('fiscalite.dashboard') }}" class="card card-flush shadow-sm h-100 text-decoration-none" style="border-top: 3px solid var(--pillar-fiscalite, #1E8E5A) !important;">
            <div class="card-body d-flex flex-column justify-content-between p-5">
                <div class="d-flex justify-content-between align-items-center mb-3 gap-2">
                    <span class="fs-7 fw-bold text-uppercase" style="color: var(--pillar-fiscalite, #1E8E5A);">04 • Fiscalité</span>
                    <div class="symbol symbol-35px symbol-circle" style="background-color: var(--pillar-fiscalite-bg, rgba(30, 142, 90, 0.1));">
                        <span class="symbol-label" style="background: transparent !important;">
                            <i class="fas fa-coins fs-5" style="color: var(--pillar-fiscalite, #1E8E5A);"></i>
                        </span>
                    </div>
                </div>
                <div class="d-flex flex-column">
                    <span class="fw-bold text-gray-900 lh-1 tabular-nums text-nowrap" style="font-size: clamp(1.15rem, 1.55vw, 1.65rem);">{{ number_format($fiscalStats['montant_encaisse'] ?? 0) }} F</span>
                    <span class="text-muted fs-8 mt-2 tabular-nums">Recouvrement {{ date('Y') }} : <strong>{{ $fiscalStats['taux_recouvrement'] ?? 0 }}%</strong></span>
                </div>
            </div>
        </a>
    </div>
</div>
<!--end::Row - Les 4 Piliers-->

<!--begin::Workspace Split — Supervision Territoriale (col-xl-8) + Panneau « Mon travail » (col-xl-4)-->
<div class="row g-5 g-xl-8 align-items-start">
    <div class="col-12 col-xl-8">
        <!--begin::Recettes Municipales & Fiscalité-->
        <div class="card card-flush shadow-sm mb-6">
            <div class="card-header pt-5">
                <h3 class="card-title align-items-start flex-column">
                    <span class="card-label fw-bolder text-gray-900 fs-3">Recettes Municipales &amp; Fiscalité {{ date('Y') }}</span>
                    <span class="text-muted mt-1 fw-semibold fs-7">Indicateurs financiers et potentiel fiscal territorial</span>
                </h3>
                <div class="card-toolbar">
                    <a href="{{ route('fiscalite.dashboard') }}" class="btn btn-primary btn-sm">
                        <i class="fas fa-chart-pie me-1 text-white"></i>
                        Tableau Fiscal Détaillé
                    </a>
                </div>
            </div>
            <div class="card-body pt-4">
                <div class="row g-4 align-items-stretch">
                    <div class="col-6 col-md-3">
                        <div class="rounded p-4 h-100" style="background-color: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <span class="fs-8 text-muted fw-bold d-block text-uppercase">Potentiel Attendu</span>
                            <span class="fw-bolder text-gray-900 text-nowrap tabular-nums" style="font-size: clamp(1rem, 1.45vw, 1.4rem);">{{ number_format($fiscalStats['montant_attendu'] ?? 0) }} F</span>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="rounded p-4 h-100" style="background-color: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <span class="fs-8 text-muted fw-bold d-block text-uppercase">Encaissé</span>
                            <span class="fw-bolder text-success text-nowrap tabular-nums" style="font-size: clamp(1rem, 1.45vw, 1.4rem);">{{ number_format($fiscalStats['montant_encaisse'] ?? 0) }} F</span>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="rounded p-4 h-100" style="background-color: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <span class="fs-8 text-muted fw-bold d-block text-uppercase">Reste à Payer</span>
                            <span class="fw-bolder text-danger text-nowrap tabular-nums" style="font-size: clamp(1rem, 1.45vw, 1.4rem);">{{ number_format($fiscalStats['montant_restant'] ?? 0) }} F</span>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="rounded p-4 h-100" style="background-color: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mb-2">
                                <span class="fs-8 text-muted fw-bold text-uppercase">Recouvrement</span>
                                <span class="fs-6 fw-bolder text-primary tabular-nums">{{ $fiscalStats['taux_recouvrement'] ?? 0 }}%</span>
                            </div>
                            <div class="progress h-8px bg-light-primary">
                                <div class="progress-bar bg-primary" role="progressbar" style="width: {{ min(100, $fiscalStats['taux_recouvrement'] ?? 0) }}%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <!--end::Recettes Municipales-->

        <!--begin::Tableaux récents-->
        <div class="row g-5 mb-5">
            <div class="col-12 col-lg-6">
                <div class="card card-flush shadow-sm h-100">
                    <div class="card-header border-0 pt-5">
                        <h3 class="card-title align-items-start flex-column">
                            <span class="card-label fw-bold text-gray-900 fs-4">Derniers Ménages Recensés</span>
                            <span class="text-muted mt-1 fw-semibold fs-7">Pilier 02 — Collecte récente</span>
                        </h3>
                    </div>
                    <div class="card-body py-3">
                        <div class="table-responsive">
                            <table class="table align-middle gs-0 gy-3">
                                <thead>
                                    <tr class="fw-bold text-muted bg-light fs-8 text-uppercase">
                                        <th class="ps-3 rounded-start">Chef de ménage</th>
                                        <th>Membres</th>
                                        <th>Carré</th>
                                        <th class="text-end pe-3 rounded-end">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($recentRecensements as $rec)
                                        <tr>
                                            <td class="ps-3">
                                                <a href="{{ route('recensement.show', $rec) }}" class="text-gray-900 fw-bold text-hover-primary fs-7 d-block">{{ $rec->chef_prenom }} {{ $rec->chef_nom }}</a>
                                                <span class="text-muted fs-8">{{ $rec->chef_telephone }}</span>
                                            </td>
                                            <td class="fs-7">
                                                <span class="fw-bold text-gray-900 tabular-nums">{{ $rec->nombre_personnes }} pers.</span>
                                            </td>
                                            <td class="fs-7">
                                                <span class="fw-semibold text-gray-800">{{ $rec->carre?->nom ?? '-' }}</span>
                                            </td>
                                            <td class="text-end pe-3">
                                                <span class="badge {{ $rec->statut->badgeClass() }} fs-8 fw-bold">{{ $rec->statut->label() }}</span>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="4" class="text-center text-muted py-5">Aucun ménage recensé pour l'instant.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-lg-6">
                <div class="card card-flush shadow-sm h-100">
                    <div class="card-header border-0 pt-5">
                        <h3 class="card-title align-items-start flex-column">
                            <span class="card-label fw-bold text-gray-900 fs-4">Dernières Habitations Relevées</span>
                            <span class="text-muted mt-1 fw-semibold fs-7">Pilier 01 — Parcelles &amp; bâti</span>
                        </h3>
                    </div>
                    <div class="card-body py-3">
                        <div class="table-responsive">
                            <table class="table align-middle gs-0 gy-3">
                                <thead>
                                    <tr class="fw-bold text-muted bg-light fs-8 text-uppercase">
                                        <th class="ps-3 rounded-start">Adresse</th>
                                        <th>Porte</th>
                                        <th>Enquêteur</th>
                                        <th class="text-end pe-3 rounded-end">Statut</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($recentMaisons as $maison)
                                        <tr>
                                            <td class="ps-3">
                                                <a href="{{ route('maison.show', $maison) }}" class="text-gray-900 fw-bold text-hover-primary fs-7 d-block">{{ \App\Helpers\ThemeHelper::truncate($maison->adresse ?: 'Adresse non renseignée', 38) }}</a>
                                                <span class="text-muted fs-8">{{ $maison->carre?->nom ?? '-' }}</span>
                                            </td>
                                            <td class="fs-7 fw-bold text-gray-900">{{ $maison->numero_porte }}</td>
                                            <td class="fs-8 text-muted">
                                                {{ $maison->enqueteur?->personne->prenom }} {{ $maison->enqueteur?->personne->nom }}
                                            </td>
                                            <td class="text-end pe-3">
                                                <span class="badge {{ $maison->statut->badgeClass() }} fs-8 fw-bold">{{ $maison->statut->label() }}</span>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="4" class="text-center text-muted py-5">Aucune habitation relevée pour l'instant.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!--begin::Panneau Latéral « Mon travail » (col-xl-4 sur Desktop, empilé sur Tablette/Mobile)-->
    <div class="col-12 col-xl-4">
        <aside class="card card-flush shadow-sm" style="border-top: 3px solid var(--inst-encre, #101B33) !important;" aria-label="Espace Mon travail">
            <div class="card-header pt-5 pb-3 border-bottom">
                <div class="card-title flex-column align-items-start">
                    <h3 class="fw-bolder text-gray-900 fs-3 mb-0">Mon travail</h3>
                </div>
                <div class="card-toolbar">
                    <span class="badge badge-light-primary fw-bold fs-8">{{ $monTravail['role_label'] }}</span>
                </div>
            </div>
            <div class="card-body pt-5">
                <!-- Mission / Campagne active réelle -->
                <div class="rounded p-4 mb-5" style="background-color: var(--inst-fond, #F1F3F5); border: 1px solid var(--inst-bordure, #E2E5E9);">
                    <span class="fs-8 text-muted fw-bold text-uppercase d-block mb-1">Mission &amp; Campagne</span>
                    @if($monTravail['campagne'])
                        <div class="fw-bold text-gray-900 fs-6">{{ $monTravail['campagne']->nom }}</div>
                        <div class="text-muted fs-8 mt-1">
                            {{ $monTravail['quartiers_actifs'] }} quartier(s) • {{ $monTravail['affectations_actives'] }} affectation(s) active(s)
                        </div>
                    @else
                        <div class="text-muted fs-7">Aucune campagne active enregistrée.</div>
                    @endif

                    @if($monTravail['affectation'])
                        <div class="mt-3 pt-3 border-top fs-8">
                            <span class="text-muted d-block">Mon secteur attribué :</span>
                            <strong class="text-gray-900">
                                {{ $monTravail['affectation']->quartier?->nom ?? 'Commune 3ᵉ' }}
                                @if($monTravail['affectation']->carre) — {{ $monTravail['affectation']->carre->nom }} @endif
                            </strong>
                        </div>
                    @endif
                </div>

                <!-- Éléments en attente / À traiter -->
                <h4 class="fs-7 fw-bold text-uppercase text-muted mb-3">À vérifier / En attente</h4>
                <div class="d-flex flex-column gap-2 mb-5">
                    <a href="{{ route('maison.index') }}" class="d-flex justify-content-between align-items-center p-3 rounded text-decoration-none" style="background: var(--inst-fond); border: 1px solid var(--inst-bordure);">
                        <span class="fs-7 fw-semibold text-gray-900"><i class="fas fa-home me-2" style="color: var(--pillar-habitat);"></i>Habitats en attente</span>
                        <span class="badge badge-light fw-bold tabular-nums">{{ $monTravail['pending_habitats'] }}</span>
                    </a>
                    <a href="{{ route('recensement.index') }}" class="d-flex justify-content-between align-items-center p-3 rounded text-decoration-none" style="background: var(--inst-fond); border: 1px solid var(--inst-bordure);">
                        <span class="fs-7 fw-semibold text-gray-900"><i class="fas fa-users me-2" style="color: var(--pillar-menages);"></i>Ménages en attente</span>
                        <span class="badge badge-light fw-bold tabular-nums">{{ $monTravail['pending_menages'] }}</span>
                    </a>
                    <a href="{{ route('operateur.index') }}" class="d-flex justify-content-between align-items-center p-3 rounded text-decoration-none" style="background: var(--inst-fond); border: 1px solid var(--inst-bordure);">
                        <span class="fs-7 fw-semibold text-gray-900"><i class="fas fa-store me-2" style="color: var(--pillar-operateurs);"></i>Opérateurs en attente</span>
                        <span class="badge badge-light fw-bold tabular-nums">{{ $monTravail['pending_operateurs'] }}</span>
                    </a>
                    <a href="{{ route('recouvrements.index') }}" class="d-flex justify-content-between align-items-center p-3 rounded text-decoration-none" style="background: var(--inst-fond); border: 1px solid var(--inst-bordure);">
                        <span class="fs-7 fw-semibold text-gray-900"><i class="fas fa-receipt me-2" style="color: var(--pillar-fiscalite);"></i>Taxes à recouvrer</span>
                        <span class="badge badge-light fw-bold tabular-nums">{{ $monTravail['taxes_a_recouvrer'] }}</span>
                    </a>
                </div>

                <!-- Prochaines actions selon rôle -->
                <h4 class="fs-7 fw-bold text-uppercase text-muted mb-3">Prochaines actions</h4>
                <div class="d-grid gap-2 mb-5">
                    <a href="{{ route('recensement.create') }}" class="btn btn-sm btn-primary text-start">
                        <i class="fas fa-plus me-2 text-white"></i>Nouvelle fiche ménage
                    </a>
                    <a href="{{ route('paiements.create') }}" class="btn btn-sm btn-light-primary text-start">
                        <i class="fas fa-cash-register me-2"></i>Enregistrer un paiement
                    </a>
                    @if($monTravail['is_superviseur'])
                        <a href="{{ route('statistics.index') }}" class="btn btn-sm btn-light text-start">
                            <i class="fas fa-chart-bar me-2"></i>Consolider les statistiques
                        </a>
                        <a href="{{ route('agent.index') }}" class="btn btn-sm btn-light text-start">
                            <i class="fas fa-user-shield me-2"></i>Suivre les agents terrain
                        </a>
                    @endif
                </div>

                @if($monTravail['recent_audit']->isNotEmpty())
                    <h4 class="fs-7 fw-bold text-uppercase text-muted mb-3">Dernières opérations</h4>
                    <div class="d-flex flex-column gap-2">
                        @foreach($monTravail['recent_audit'] as $log)
                            <div class="fs-8 p-2 rounded" style="background: var(--inst-fond); border: 1px solid var(--inst-bordure);">
                                <div class="fw-bold text-gray-900">{{ $log->action }} • {{ class_basename($log->object_class ?? 'Système') }}</div>
                                <div class="text-muted">{{ $log->created_at?->diffForHumans() }}</div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </aside>
    </div>
    <!--end::Panneau Latéral Mon travail-->
</div>
<!--end::Workspace Split-->
@endsection
