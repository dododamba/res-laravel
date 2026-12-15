@php($c = ['active' => 'success', 'future' => 'info', 'suspendue' => 'warning', 'terminee' => 'secondary', 'revoquee' => 'danger'][$aff->etat()])
<span class="badge badge-light-{{ $c }} py-1 px-3 fs-8">{{ $aff->etatLibelle() }}</span>
