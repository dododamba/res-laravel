{{-- [BE-019] Page 429 lisible en français (limitation de débit des actions web, ex. créances de l'exercice, connexion).
     Autonome : n'utilise pas layouts.app (pas de dépendance au ThemeHelper ni à la session). --}}
@php
    $retryAfter = isset($exception) && method_exists($exception, 'getHeaders')
        ? (int) ($exception->getHeaders()['Retry-After'] ?? 0)
        : 0;
    $retour = url()->previous() !== url()->current() ? url()->previous() : url('/');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Trop de demandes</title>
    <link href="{{ asset('assets/css/style.bundle.css') }}" rel="stylesheet" type="text/css" />
</head>
<body class="bg-light">
    <main class="d-flex flex-column flex-center min-vh-100 p-10">
        <div class="card shadow-sm mw-500px w-100">
            <div class="card-body p-10 text-center">
                <h1 class="fw-bold text-gray-900 fs-2 mb-4">Trop de demandes</h1>
                <p class="text-gray-700 fs-6 mb-2">
                    Cette action a été demandée trop de fois en peu de temps. Aucune nouvelle demande n'a été traitée.
                </p>
                <p class="text-gray-700 fs-6 mb-8">
                    @if($retryAfter > 0)
                        Patientez environ {{ $retryAfter }} seconde(s) avant de réessayer.
                    @else
                        Patientez une minute avant de réessayer.
                    @endif
                </p>
                <a href="{{ $retour }}" class="btn btn-primary">Revenir à la page précédente</a>
            </div>
        </div>
    </main>
</body>
</html>
