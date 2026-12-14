<!--begin::Footer-->
<div id="kt_app_footer" class="app-footer">
    <!--begin::Footer container-->
    <div class="app-container container-fluid d-flex flex-column flex-md-row flex-stack py-3">
        <!--begin::Copyright-->
        <div class="text-gray-900 order-2 order-md-1">
            <span class="text-muted fw-semibold me-1">{{ date('Y') }} &copy;</span>
            <span class="text-gray-800 fw-semibold">Mairie du 3ᵉ Arrondissement de N'Djaména — Service Recensement &amp; Fiscalité</span>
        </div>
        <!--end::Copyright-->

        <!--begin::Menu-->
        <ul class="menu menu-gray-600 menu-hover-primary fw-semibold order-1">
            {{-- SEC-028 : masqué tant que le mot de passe doit être changé. --}}
            @if(! auth()->user()?->must_change_password)
            <li class="menu-item">
                <a href="{{ route('dashboard') }}" class="menu-link px-2">Tableau de bord</a>
            </li>
            @endif
            <li class="menu-item">
                <a href="{{ route('profile.show') }}" class="menu-link px-2">Mon profil</a>
            </li>
        </ul>
        <!--end::Menu-->
    </div>
    <!--end::Footer container-->
</div>
<!--end::Footer-->
