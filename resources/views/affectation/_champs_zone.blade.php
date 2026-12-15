{{-- Quartier, carré, campagne : communs à la création et au transfert --}}
<div class="col-md-6 fv-row">
    <label class="required fs-6 fw-semibold mb-2" for="quartier_id">{{ $titreQuartier ?? 'Quartier' }}</label>
    <select id="quartier_id" name="quartier_id" class="form-select form-select-solid @error('quartier_id') is-invalid @enderror" required>
        <option value="">Sélectionner un quartier...</option>
        @foreach($quartiers as $q)
            <option value="{{ $q->id }}" @selected(old('quartier_id') === $q->id)>{{ $q->nom }}</option>
        @endforeach
    </select>
    @error('quartier_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<div class="col-md-6 fv-row">
    <label class="fs-6 fw-semibold mb-2" for="carre_id">Carré (facultatif)</label>
    <select id="carre_id" name="carre_id" class="form-select form-select-solid @error('carre_id') is-invalid @enderror">
        <option value="">Tout le quartier</option>
        @foreach($quartiers as $q)
            @foreach($q->carres as $c)
                <option value="{{ $c->id }}" data-quartier="{{ $q->id }}" @selected(old('carre_id') === $c->id)>{{ $c->nom }}</option>
            @endforeach
        @endforeach
    </select>
    @error('carre_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
@if($campagnes->isNotEmpty())
<div class="col-md-6 fv-row">
    <label class="fs-6 fw-semibold mb-2" for="campagne_id">Campagne</label>
    <select id="campagne_id" name="campagne_id" class="form-select form-select-solid @error('campagne_id') is-invalid @enderror">
        <option value="">{{ $campagnes->count() === 1 ? 'Campagne ouverte (automatique)' : 'Sans campagne' }}</option>
        @foreach($campagnes as $c)
            <option value="{{ $c->id }}" @selected(old('campagne_id') === $c->id)>{{ $c->nom }}</option>
        @endforeach
    </select>
    @error('campagne_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
@endif
<script>
    // Seuls les carrés du quartier choisi sont proposés (le serveur le contrôle aussi).
    document.addEventListener('DOMContentLoaded', function () {
        var q = document.getElementById('quartier_id'), c = document.getElementById('carre_id');
        var toutes = Array.prototype.slice.call(c.options, 1);
        function filtrer() {
            var choisi = c.value;
            while (c.options.length > 1) { c.remove(1); }
            toutes.forEach(function (o) { if (o.dataset.quartier === q.value) { c.add(o); } });
            c.value = choisi;
            if (c.selectedIndex < 0) { c.value = ''; }
        }
        q.addEventListener('change', filtrer);
        filtrer();
    });
</script>
