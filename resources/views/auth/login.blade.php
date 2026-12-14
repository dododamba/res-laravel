<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connexion - Mairie du 3ᵉ Arrondissement de N'Djaména</title>

    <!-- Metronic Bootstrap 5 Stylesheets & Institutional Theme -->
    <link href="{{ asset('assets/css/style.bundle.css') }}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('assets/plugins/global/plugins.bundle.css') }}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('css/institutional-theme.css') }}" rel="stylesheet" type="text/css" />

    <style>
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background-color: var(--inst-fond, #F1F3F5);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--inst-encre, #101B33);
            margin: 0;
            padding: 1rem;
        }

        .login-card {
            background-color: var(--inst-carte, #FFFFFF);
            border-radius: 12px;
            border: 1px solid var(--inst-bordure, #E2E5E9);
            box-shadow: 0 2px 8px rgba(16, 27, 51, 0.06);
            width: 100%;
            max-width: 440px;
            padding: 2.25rem;
        }

        .brand-logo-wrap {
            width: 84px;
            height: 84px;
            border-radius: 50%;
            background-color: #FFFFFF;
            border: 1px solid var(--inst-bordure, #E2E5E9);
            box-shadow: 0 2px 8px rgba(16, 27, 51, 0.05);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px;
            margin-bottom: 1.25rem;
        }

        .brand-logo {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .form-label {
            font-size: 0.875rem;
            font-weight: 600;
            color: var(--inst-encre, #101B33);
            margin-bottom: 0.5rem;
            display: block;
        }

        .form-control {
            background-color: var(--inst-fond, #F1F3F5);
            border: 1px solid var(--inst-bordure, #E2E5E9);
            border-radius: 10px;
            padding: 0.7rem 0.9rem;
            min-height: 46px;
            font-size: 0.9375rem;
            color: var(--inst-encre, #101B33);
            transition: border-color 150ms cubic-bezier(0.23, 1, 0.32, 1), background-color 150ms cubic-bezier(0.23, 1, 0.32, 1), box-shadow 150ms cubic-bezier(0.23, 1, 0.32, 1);
            box-shadow: none !important;
        }

        .form-control::placeholder {
            color: var(--inst-texte-sec, #5C6270);
            opacity: 0.75;
        }

        .form-control:focus {
            background-color: #FFFFFF;
            border-color: var(--inst-encre, #101B33);
            box-shadow: 0 0 0 3px rgba(16, 27, 51, 0.12) !important;
        }

        .form-check-input {
            border-radius: 0.25rem;
            border-color: var(--inst-bordure, #E2E5E9);
        }

        .form-check-input:checked {
            background-color: var(--inst-encre, #101B33);
            border-color: var(--inst-encre, #101B33);
        }

        .btn-login-submit {
            min-height: 48px;
            background-color: var(--inst-encre, #101B33);
            border: 1px solid var(--inst-encre, #101B33);
            border-radius: 12px;
            padding: 0.75rem 1.5rem;
            font-size: 0.9375rem;
            font-weight: 600;
            color: #FFFFFF;
            cursor: pointer;
            transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1), background-color 160ms cubic-bezier(0.23, 1, 0.32, 1);
        }

        .btn-login-submit:hover {
            background-color: var(--inst-encre-hover, #0B1426);
        }

        .btn-login-submit:active {
            transform: scale(0.97);
        }

        .login-subtitle {
            color: var(--inst-texte-sec, #5C6270);
        }

        .alert-inst-success {
            background-color: rgba(30, 142, 90, 0.12);
            border: 1px solid rgba(30, 142, 90, 0.3);
            border-radius: 10px;
            color: #1E8E5A;
            padding: 0.875rem;
            font-size: 0.875rem;
            font-weight: 500;
        }

        .alert-inst-danger {
            background-color: rgba(214, 69, 69, 0.12);
            border: 1px solid rgba(214, 69, 69, 0.3);
            border-radius: 10px;
            color: #B42318;
            padding: 0.875rem;
            font-size: 0.875rem;
            font-weight: 500;
        }
    </style>
</head>
<body>

    <div class="d-flex flex-column align-items-center justify-content-center w-100 p-3">
        <!--begin::Card wrapper-->
        <div class="login-card">
            <!--begin::Form-->
            <form class="form w-100" id="kt_sign_in_form" method="POST" action="{{ route('login') }}">
                @csrf

                <!--begin::Header-->
                <div class="text-center mb-8">
                    <div class="brand-logo-wrap">
                        <img alt="Logo Mairie du 3ᵉ Arrondissement" src="{{ asset('logo.png') }}" class="brand-logo" />
                    </div>
                    <h1 class="fw-bolder mb-1 fs-3" style="color: var(--inst-encre, #101B33);">Administration Communale</h1>
                    <p class="login-subtitle fw-medium fs-6 mb-0">Mairie du 3ᵉ Arrondissement — N'Djaména</p>
                </div>
                <!--end::Header-->

                <!-- Alertes de validations ou flashs -->
                @if(session('success'))
                    <div class="alert-inst-success d-flex align-items-center mb-6" role="status">
                        <span class="fw-semibold">{{ session('success') }}</span>
                    </div>
                @endif

                @if($errors->any())
                    <div class="alert-inst-danger mb-6" role="alert">
                        <div class="d-flex flex-column">
                            @foreach ($errors->all() as $error)
                                <span class="fw-semibold mb-1">{{ $error }}</span>
                            @endforeach
                        </div>
                    </div>
                @endif

                <!-- Champ : Email -->
                <div class="mb-5">
                    <label class="form-label" for="login_email">Adresse Email</label>
                    <input id="login_email" class="form-control" type="email" placeholder="agent@recensement.gov" name="email" value="{{ old('email') }}" required autocomplete="username" />
                </div>

                <!-- Champ : Mot de passe -->
                <div class="mb-5">
                    <label class="form-label" for="login_password">Mot de passe</label>
                    <input id="login_password" class="form-control" type="password" placeholder="Saisissez votre mot de passe" name="password" required autocomplete="current-password" />
                </div>

                <!-- Option : Se souvenir de moi -->
                <div class="mb-6 d-flex align-items-center justify-content-between">
                    <label class="form-check form-check-custom form-check-solid d-flex align-items-center cursor-pointer" for="remember">
                        <input class="form-check-input" type="checkbox" name="remember" id="remember" />
                        <span class="form-check-label login-subtitle fw-semibold fs-6 ms-2 user-select-none">Se souvenir de moi</span>
                    </label>
                </div>

                <!-- Bouton de Soumission principal -->
                <div class="d-grid">
                    <button type="submit" id="kt_sign_in_submit" class="btn-login-submit w-100">
                        Se connecter
                    </button>
                </div>

                <p class="text-center login-subtitle fs-8 mt-5 mb-0">
                    En cas de perte d'accès, contactez l'administrateur système.
                </p>
            </form>
            <!--end::Form-->
        </div>
        <!--end::Card wrapper-->

        <div class="text-center mt-6 login-subtitle fs-7 fw-medium">
            Mairie du 3ᵉ Arrondissement de N'Djaména &copy; {{ date('Y') }}
        </div>
    </div>

    <script src="{{ asset('assets/plugins/global/plugins.bundle.js') }}"></script>
    <script src="{{ asset('assets/js/scripts.bundle.js') }}"></script>
</body>
</html>
