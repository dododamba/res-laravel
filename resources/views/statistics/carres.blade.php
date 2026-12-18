@extends('layouts.app')

@section('title', 'Statistiques des Carrés - ' . $quartier->nom)
@section('page_title', 'Carrés du Quartier : ' . $quartier->nom)
@section('page_subtitle', 'Ventilation territoriale (Niveau 3)')

@section('actions')
    <a href="{{ route('statistics.index') }}" class="btn btn-sm btn-light">
        <i class="fas fa-arrow-left me-1"></i>Retour aux Statistiques
    </a>
@endsection

@section('content')
<div class="card card-flush shadow-sm">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle table-row-dashed fs-6 gy-5">
                <thead>
                    <tr class="text-start text-muted fw-bold fs-7 text-uppercase gs-0">
                        <th>Carré</th>
                        <th class="text-center">Ménages</th>
                        <th class="text-center">Habitats</th>
                        <th class="text-center">Opérateurs</th>
                        <th class="text-center">Total Fiches</th>
                        <th class="text-end">Montant Encaissé</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($carreStats['items'] ?? [] as $c)
                        <tr>
                            <td class="fw-bold text-gray-900">{{ $c['nom'] }}</td>
                            <td class="text-center"><span class="badge badge-light-warning">{{ $c['menages'] }}</span></td>
                            <td class="text-center"><span class="badge badge-light-primary">{{ $c['habitats'] }}</span></td>
                            <td class="text-center"><span class="badge badge-light-danger">{{ $c['operateurs'] }}</span></td>
                            <td class="text-center fw-bold">{{ $c['fiches_collectees'] }}</td>
                            <td class="text-end fw-bold text-success">{{ number_format($c['montantEncaisse']) }} FCFA</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted py-10">Aucun carré répertorié dans ce quartier.</td>
                        </tr>
                    @endforelse
                    @if(($carreStats['sans_carre']['fiches_collectees'] ?? 0) > 0)
                        <tr>
                            <td class="text-muted">Sans carré renseigné</td>
                            <td class="text-center">{{ $carreStats['sans_carre']['menages'] }}</td>
                            <td class="text-center">{{ $carreStats['sans_carre']['habitats'] }}</td>
                            <td class="text-center">{{ $carreStats['sans_carre']['operateurs'] }}</td>
                            <td class="text-center fw-bold">{{ $carreStats['sans_carre']['fiches_collectees'] }}</td>
                            <td class="text-end">{{ number_format($carreStats['sans_carre']['montantEncaisse']) }} FCFA</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
