{{--
    Section mot de passe du formulaire user/edit.
    $forcePasswordChange (bool) : SEC-028, changement imposé (must_change_password) en édition de soi.
--}}
@if($forcePasswordChange)
    <div class="mb-8 p-5 rounded border border-warning border-dashed bg-light-warning" id="password-section">
        <h5 class="text-gray-900 fw-bold mb-2"><i class="fas fa-lock text-warning me-2" aria-hidden="true"></i>Nouveau mot de passe (obligatoire)</h5>
        <p class="text-gray-700 fs-7 mb-4" id="password-help">Saisissez un mot de passe d'au moins 8 caractères, différent de celui qui vous a été communiqué, puis confirmez-le.</p>
@else
    <div class="mb-8" id="password-section">
        <h5 class="text-danger fw-bold mb-4"><i class="fas fa-lock text-danger me-2"></i>4. Sécurité (Modification optionnelle du Mot de Passe)</h5>
        <p class="text-muted fs-7 mb-4" id="password-help">Laissez les champs ci-dessous <strong>vides</strong> si vous ne souhaitez pas modifier votre mot de passe de connexion.</p>
@endif

        <div class="row g-9">
            <!-- Nouveau mot de passe -->
            <div class="col-md-6 fv-row">
                <label for="password" class="{{ $forcePasswordChange ? 'required ' : '' }}fs-6 fw-semibold mb-2">Nouveau mot de passe</label>
                <input type="password" id="password" name="password"
                       class="form-control form-control-solid @error('password') is-invalid @enderror"
                       placeholder="Saisir un nouveau mot de passe" autocomplete="new-password"
                       aria-describedby="password-help{{ $errors->has('password') ? ' password-error' : '' }}"
                       @if($forcePasswordChange) required aria-required="true" minlength="8" autofocus @endif
                       @error('password') aria-invalid="true" @enderror />
                @error('password')
                    <div class="invalid-feedback" id="password-error">{{ $message }}</div>
                @enderror
            </div>

            <!-- Confirmation -->
            <div class="col-md-6 fv-row">
                <label for="password_confirmation" class="{{ $forcePasswordChange ? 'required ' : '' }}fs-6 fw-semibold mb-2">Confirmer le mot de passe</label>
                <input type="password" id="password_confirmation" name="password_confirmation"
                       class="form-control form-control-solid" placeholder="Ressaisir le mot de passe" autocomplete="new-password"
                       @if($forcePasswordChange) required aria-required="true" @endif />
            </div>
        </div>
    </div>
