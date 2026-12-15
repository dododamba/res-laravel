@php($q = $aff->quartier ?? $aff->carre?->quartier)
<span class="fw-bold text-gray-800">{{ $q?->nom ?? 'Quartier inconnu' }}</span>
<span class="text-muted fs-8 d-block">{{ $aff->carre ? 'Carré : '.$aff->carre->nom : 'Tout le quartier' }}</span>
