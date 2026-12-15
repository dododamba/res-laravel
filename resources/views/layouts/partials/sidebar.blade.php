@php
    // SEC-028 : tant que le mot de passe doit être changé, toutes les routes sauf profil/paramètres/déconnexion
    // redirigent vers /settings : on n'affiche donc pas le menu de navigation.
    $navRestricted = (bool) auth()->user()?->must_change_password;
@endphp
<!--begin::Sidebar-->
<div id="kt_app_sidebar" class="app-sidebar flex-column" data-kt-drawer="true" data-kt-drawer-name="app-sidebar" data-kt-drawer-activate="{default: true, lg: false}" data-kt-drawer-overlay="true" data-kt-drawer-width="225px" data-kt-drawer-direction="start" data-kt-drawer-toggle="#kt_app_sidebar_mobile_toggle">

    <!--begin::Logo-->
    <div class="app-sidebar-logo px-6 d-flex align-items-center gap-3" id="kt_app_sidebar_logo">
        <a href="{{ $navRestricted ? route('profile.edit') : route('dashboard') }}" class="d-flex align-items-center gap-3 text-decoration-none w-100">
            <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-white p-1 flex-shrink-0" style="width: 38px; height: 38px;">
                <img src="{{ asset('logo.png') }}" class="w-100 h-100" style="object-fit: contain;" alt="Logo Mairie 3ᵉ Arrondissement" />
            </span>
            <span class="d-flex flex-column app-sidebar-logo-default lh-sm overflow-hidden">
                <span class="text-white fw-bold fs-6 text-truncate">Mairie du 3ᵉ</span>
                <span class="fw-semibold fs-8 text-truncate" style="color: #F2C200;">N'Djaména</span>
            </span>
        </a>
    </div>
    <!--end::Logo-->

    <!--begin::sidebar menu-->
    <div class="app-sidebar-menu overflow-hidden flex-column-fluid">
        <div id="kt_app_sidebar_menu_wrapper" class="app-sidebar-wrapper hover-scroll-overlay-y my-5" data-kt-scroll="true" data-kt-scroll-activate="true" data-kt-scroll-height="auto" data-kt-scroll-dependencies="#kt_app_sidebar_logo, #kt_app_sidebar_footer" data-kt-scroll-wrappers="#kt_app_sidebar_menu" data-kt-scroll-offset="5px">

            <!--begin::Menu-->
            <div class="menu menu-column menu-rounded menu-sub-indention px-3" id="kt_app_sidebar_menu" data-kt-menu="true" data-kt-menu-expand="false">

                @if($navRestricted)
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('profile.edit') ? 'active' : '' }}" href="{{ route('profile.edit') }}" @if(request()->routeIs('profile.edit')) aria-current="page" @endif>
                        <span class="menu-icon"><i class="fas fa-key fs-4" aria-hidden="true"></i></span>
                        <span class="menu-title">Changer mon mot de passe</span>
                    </a>
                </div>
                <div class="menu-item">
                    <div class="menu-content">
                        <span class="text-gray-500 fs-8">Les autres rubriques seront accessibles après le changement de votre mot de passe.</span>
                    </div>
                </div>
                @else

                <!-- Tableau de bord -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/general/gen025.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Tableau de bord</span>
                    </a>
                </div>

                <!-- Statistiques Territoriales -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('statistics.*') ? 'active' : '' }}" href="{{ route('statistics.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/graphs/gra001.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Statistiques Territoriales</span>
                    </a>
                </div>

                <!-- Section : Enquêtes Terrain -->
                <div class="menu-item pt-5">
                    <div class="menu-content">
                        <span class="menu-heading fw-bold text-uppercase fs-8">Enquêtes de Saisies</span>
                    </div>
                </div>

                <!-- Recensement Ménages -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('recensement.*') ? 'active' : '' }}" href="{{ route('recensement.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/communication/com013.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Recensement Ménages</span>
                    </a>
                </div>

                <!-- Habitations (Maisons) -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('maison.*') ? 'active' : '' }}" href="{{ route('maison.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/general/gen001.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Fiches Habitations</span>
                    </a>
                </div>

                <!-- Opérateurs Économiques -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('operateur.*') ? 'active' : '' }}" href="{{ route('operateur.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/finance/fin006.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Opérateurs Économiques</span>
                    </a>
                </div>

                <!-- Section : Fiscalité Municipale -->
                <div class="menu-item pt-5">
                    <div class="menu-content">
                        <span class="menu-heading fw-bold text-uppercase fs-8">Fiscalité Municipale</span>
                    </div>
                </div>

                <!-- Menu Déroulant : Fiscalité Municipale -->
                <div class="menu-item menu-accordion {{ request()->routeIs('taxes.*') || request()->routeIs('paiements.*') || request()->routeIs('recouvrements.*') || request()->routeIs('exonerations.*') || request()->routeIs('fiscalite.*') ? 'here show' : '' }}" data-kt-menu-trigger="click">
                    <span class="menu-link">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/finance/fin008.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Gestion des Taxes</span>
                        <span class="menu-arrow"></span>
                    </span>
                    <div class="menu-sub menu-sub-accordion">
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('taxes.*') ? 'active' : '' }}" href="{{ route('taxes.index') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Taxes Municipales</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('paiements.*') ? 'active' : '' }}" href="{{ route('paiements.index') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Paiements &amp; Encaissements</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('recouvrements.*') ? 'active' : '' }}" href="{{ route('recouvrements.index') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Recouvrements &amp; Relances</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('exonerations.*') ? 'active' : '' }}" href="{{ route('exonerations.index') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Exonérations</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('fiscalite.dashboard') ? 'active' : '' }}" href="{{ route('fiscalite.dashboard') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Tableau de Bord Fiscal</span>
                            </a>
                        </div>
                    </div>
                </div>

                @can('USER_MANAGE')
                <!-- Section : Administration & RH -->
                <div class="menu-item pt-5">
                    <div class="menu-content">
                        <span class="menu-heading fw-bold text-uppercase fs-8">Administration</span>
                    </div>
                </div>

                <!-- Agents Territoriaux -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('agent.*') ? 'active' : '' }}" href="{{ route('agent.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/communication/com006.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Agents Territoriaux</span>
                    </a>
                </div>

                <!-- Affectations (AFF-001) -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('affectation.*') ? 'active' : '' }}" href="{{ route('affectation.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/general/gen018.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Affectations</span>
                    </a>
                </div>

                <!-- Utilisateurs Système -->
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('user.*') ? 'active' : '' }}" href="{{ route('user.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/communication/com005.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Utilisateurs &amp; RBAC</span>
                    </a>
                </div>

                @can('AUDIT_VIEW')
                <div class="menu-item">
                    <a class="menu-link {{ request()->routeIs('audit.*') ? 'active' : '' }}" href="{{ route('audit.index') }}">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/general/gen005.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Journal d'Audit</span>
                    </a>
                </div>
                @endcan
                @endcan

                <!-- Section : Configurations Paramétriques -->
                @can('PARAM_VIEW')
                <div class="menu-item pt-5">
                    <div class="menu-content">
                        <span class="menu-heading fw-bold text-uppercase fs-8">Paramétrages Métiers</span>
                    </div>
                </div>

                <!-- Menu Déroulant : Hiérarchie Géographique -->
                <div class="menu-item menu-accordion {{ request()->routeIs('quartier.*') || request()->routeIs('carre.*') || request()->is('admin/secteur*') || request()->is('admin/avenue*') ? 'here show' : '' }}" data-kt-menu-trigger="click">
                    <span class="menu-link">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/maps/map008.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Découpage Territorial</span>
                        <span class="menu-arrow"></span>
                    </span>
                    <div class="menu-sub menu-sub-accordion">
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('quartier.*') ? 'active' : '' }}" href="{{ route('quartier.index') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Quartiers</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->routeIs('carre.*') ? 'active' : '' }}" href="{{ route('carre.index') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Carrés (Blocs)</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/secteur*') ? 'active' : '' }}" href="{{ url('admin/secteur') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Secteurs</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/avenue*') ? 'active' : '' }}" href="{{ url('admin/avenue') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Avenues (Voies)</span>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Menu Déroulant : Référentiels Métiers -->
                <div class="menu-item menu-accordion {{ request()->is('admin/besoin-prioritaire*') || request()->is('admin/source-eau*') || request()->is('admin/source-energie*') || request()->is('admin/assainissement*') || request()->is('admin/fonction*') || request()->is('admin/type-batiment*') || request()->is('admin/type-propriete*') || request()->is('admin/categorie-activite*') || request()->is('admin/categorie-operateur*') ? 'here show' : '' }}" data-kt-menu-trigger="click">
                    <span class="menu-link">
                        <span class="menu-icon">
                            {!! $theme->getSvgIcon('duotune/coding/cod001.svg', 'svg-icon-2') !!}
                        </span>
                        <span class="menu-title">Nomenclatures d'Enquêtes</span>
                        <span class="menu-arrow"></span>
                    </span>
                    <div class="menu-sub menu-sub-accordion">
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/besoin-prioritaire*') ? 'active' : '' }}" href="{{ url('admin/besoin-prioritaire') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Besoins Prioritaires</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/source-eau*') ? 'active' : '' }}" href="{{ url('admin/source-eau') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Sources d'Eau</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/source-energie*') ? 'active' : '' }}" href="{{ url('admin/source-energie') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Sources d'Énergie</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/assainissement*') ? 'active' : '' }}" href="{{ url('admin/assainissement') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Modes d'Assainissement</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/type-batiment*') ? 'active' : '' }}" href="{{ url('admin/type-batiment') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Types de Bâtiment</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/type-propriete*') ? 'active' : '' }}" href="{{ url('admin/type-propriete') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Types de Propriété</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/categorie-activite*') ? 'active' : '' }}" href="{{ url('admin/categorie-activite') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Catégories d'Activité</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/categorie-operateur*') ? 'active' : '' }}" href="{{ url('admin/categorie-operateur') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Catégories d'Opérateur</span>
                            </a>
                        </div>
                        <div class="menu-item">
                            <a class="menu-link {{ request()->is('admin/fonction*') ? 'active' : '' }}" href="{{ url('admin/fonction') }}">
                                <span class="menu-bullet"><span class="bullet bullet-dot"></span></span>
                                <span class="menu-title">Fonctions administratives</span>
                            </a>
                        </div>
                    </div>
                </div>
                @endcan

                @endif

            </div>
            <!--end::Menu-->

        </div>
    </div>
    <!--end::sidebar menu-->

</div>
<!--end::Sidebar-->
