<?php

namespace App\Services\Census;

use App\Enums\EntrepriseTaille;
use App\Models\Maison;
use App\Models\MembreMenage;
use App\Models\Operateur;
use App\Models\Parameters\Assainissement;
use App\Models\Parameters\Avenue;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\CategorieActivite;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\GestionDechet;
use App\Models\Parameters\Secteur;
use App\Models\Parameters\SourceEau;
use App\Models\Parameters\SourceEnergie;
use App\Models\Parameters\TypeBatiment;
use App\Models\Parameters\TypePropriete;
use App\Models\Recensement;
use App\Rules\Telephone;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;

/**
 * [BE-001 / DEC-019] Normalisation d'une fiche terrain (ménage, habitat, opérateur) SANS RIEN DEVINER.
 *
 * Entrée : le corps envoyé par le mobile ou l'API (clés camelCase ou snake_case, alias historiques).
 * Sortie : NormalizedRecord (colonnes, membres, besoins, champs manquants, erreurs).
 *
 * Règles :
 * - Champ absent ou vide → NULL. Jamais de valeur inventée (« Inconnu », âge 35, 0600000000, H = F = 1,
 *   compteur 0, nom généré, `first()` sur un référentiel…).
 * - Champ attendu absent → ajouté à `missingFields` ; la fiche est acceptée « incomplète »
 *   (`est_incomplet = true`, `champs_manquants` = liste). Champs attendus = champs OBLIGATOIRES des
 *   formulaires mobiles seulement (classe A de FORM_SIMPLIFICATION/02_VALIDATION_MATRIX.md, FORM-001) :
 *   un champ facultatif absent (adresse, téléphone, carré, secteur, âge…) reste NULL sans marquer la fiche.
 * - Modification (`$existing` fourni) : clé ABSENTE du corps → valeur du serveur conservée ; clé transmise
 *   vide ou null → champ effacé (BE-043 pour l'opérateur, étendu au ménage et à l'habitat par FORM-001).
 * - Donnée invalide (type, format, id de référentiel inconnu, plus d'un « Chef ») → `errors` ; l'appelant
 *   refuse la fiche (422 `validation_failed`, ou `rejected`/`validation` dans /sync).
 * - Référentiels : résolus PAR IDENTIFIANT EXACT uniquement (contrat gelé §3.6 ; BE-022) ; aucun LIKE,
 *   aucun libellé.
 * - Quartier et carré : recopiés tels quels ; leur cohérence et le périmètre sont contrôlés par
 *   RecordWriteAuthorization (a03) — jamais de rattachement par défaut ici. Secteur : contrôlé ici
 *   (LocationConsistency).
 * - Téléphone renseigné : format contrôlé (Rules\Telephone) ; vide : accepté.
 * - Ménage : compteurs calculés depuis les membres (HouseholdCompositionService, DEC-042).
 *
 * N'écrit rien en base (les référentiels sont seulement lus).
 */
class RecordCompletenessService
{
    /** Champs d'identification attendus pour un membre (formulaire mobile memberForm). */
    private const MEMBER_EXPECTED = ['nom', 'prenom', 'sexe', 'lien'];

    private const GPS_KEYS = [
        'gps_latitude' => ['gps_latitude', 'gpsLatitude'],
        'gps_longitude' => ['gps_longitude', 'gpsLongitude'],
        'gps_precision' => ['gps_precision', 'gpsPrecision'],
        'gps_date_capture' => ['gps_date_capture', 'gpsDateCapture'],
    ];

    private const MEMBER_ALIASES = [
        'nom' => ['nom'],
        'prenom' => ['prenom'],
        'sexe' => ['sexe'],
        'age' => ['age'],
        'date_naissance' => ['date_naissance', 'dateNaissance'],
        'lien' => ['lien'],
        'niveau_scolaire' => ['niveau_scolaire', 'niveauScolaire'],
        'profession' => ['profession'],
        'situation_matrimoniale' => ['situation_matrimoniale', 'situationMatrimoniale'],
        'telephone' => ['telephone'],
        'est_handicape' => ['est_handicape', 'estHandicape', 'handicape'],
    ];

    /** Ancien format mobile : chef saisi hors de la liste des membres. */
    private const CHEF_LEGACY_ALIASES = [
        'nom' => ['chefNom', 'chef_nom'],
        'prenom' => ['chefPrenom', 'chef_prenom'],
        'sexe' => ['chefSexe', 'chef_sexe'],
        'age' => ['chefAge', 'chef_age'],
        'telephone' => ['telephonePrincipal', 'chefTelephone', 'chef_telephone'],
        'profession' => ['chefProfession', 'chef_profession'],
        'niveau_scolaire' => ['chefInstruction', 'chef_instruction'],
        'situation_matrimoniale' => ['situationMatrimoniale', 'situation_matrimoniale'],
    ];

    public function __construct(private readonly HouseholdCompositionService $composition) {}

    // =====================================================================================
    // Ménage (Recensement)
    // =====================================================================================

    /** Ménage : colonne → clés du corps (hors colonnes calculées depuis les membres). */
    private const RECENSEMENT_KEYS = [
        'quartier_id' => ['quartier_id', 'quartierId'],
        'carre_id' => ['carre_id', 'carreId'],
        'secteur_id' => ['secteur_id', 'secteurId'],
        'avenue_id' => ['avenue_id', 'avenueId'],
        'numero_porte' => ['numero_porte', 'numeroPorte'],
        'adresse' => ['adresse'],
        'chef_telephone' => ['telephonePrincipal', 'chefTelephone', 'chef_telephone'],
        'chef_telephone2' => ['telephoneSecondaire', 'chef_telephone2', 'chefTelephone2'],
        'chef_email' => ['chefEmail', 'chef_email'],
        'observations' => ['observations'],
        'besoins_autres' => ['besoinsAutres', 'besoins_autres'],
        'nom_recensement' => ['nom_recensement', 'nomRecensement'],
    ] + self::GPS_KEYS;

    /**
     * @param  array<string, mixed>  $payload  fiche ménage (format mobile ou API)
     * @param  Recensement|null  $existing  fiche déjà enregistrée que le corps met à jour (push /sync)
     */
    public function normalizeRecensement(array $payload, ?Recensement $existing = null): NormalizedRecord
    {
        $errors = [];
        $k = self::RECENSEMENT_KEYS;
        $missing = [];
        $recordUuid = $this->text($payload, ['uuid', 'id']);

        $attributes = [
            'quartier_id' => $this->text($payload, $k['quartier_id']),
            'carre_id' => $this->text($payload, $k['carre_id']),
            'secteur_id' => $this->reference($payload, $k['secteur_id'], Secteur::class, 'secteur_id', $errors),
            'avenue_id' => $this->reference($payload, $k['avenue_id'], Avenue::class, 'avenue_id', $errors),
            'numero_porte' => $this->text($payload, $k['numero_porte']),
            'adresse' => $this->text($payload, $k['adresse']),
            'chef_telephone' => $this->telephone($payload, $k['chef_telephone'], 'chef_telephone', $errors),
            'chef_telephone2' => $this->telephone($payload, $k['chef_telephone2'], 'chef_telephone2', $errors),
            'chef_email' => $this->text($payload, $k['chef_email']),
            'observations' => $this->text($payload, $k['observations']),
            'besoins_autres' => $this->text($payload, $k['besoins_autres']),
            'nom_recensement' => $this->text($payload, $k['nom_recensement']),
        ] + $this->gps($payload, $errors);
        $attributes = $this->keepAbsent($attributes, $payload, $k, $existing);
        $this->checkSecteur($attributes, $errors);

        // --- Membres (DEC-014) --------------------------------------------------------------
        $rawMembers = $payload['members'] ?? $payload['membres'] ?? [];
        // FORM-001 : mise à jour sans liste de membres ni identité du chef → membres du serveur conservés.
        $membersAbsent = $existing !== null && ! $this->hasKey($payload, array_merge(
            ['members', 'membres'],
            ...array_values(array_diff_key(self::CHEF_LEGACY_ALIASES, ['telephone' => true])),
        ));
        if ($membersAbsent) {
            $rawMembers = $existing->membres()->get()->map(fn (MembreMenage $m) => $m->getAttributes())->all();
        }
        if (! is_array($rawMembers)) {
            $errors['members'][] = 'La liste des membres doit être un tableau.';
            $rawMembers = [];
        }

        $members = [];
        $memberPaths = [];
        foreach (array_values($rawMembers) as $index => $raw) {
            if (! is_array($raw)) {
                $errors["members.$index"][] = 'Membre invalide.';

                continue;
            }
            $member = $this->member($raw, "members.$index", $errors);
            $member['id'] = $this->text($raw, ['uuid', 'id']) ?? $this->derivedMemberId($recordUuid, 'membre:'.$index);
            $member['ordre'] = $index + 1;
            $members[] = $member;
            $memberPaths[] = "members.$index";
        }

        $chefIndexes = array_keys(array_filter($members, fn ($m) => $this->composition->isChef($m)));
        if (count($chefIndexes) > 1) {
            $errors['members'][] = 'Un seul membre de lien « Chef » est autorisé par ménage.';
        }

        // Ancien format : chef transmis par chefNom/chefSexe/… hors de la liste → membre « Chef ».
        if ($chefIndexes === [] && $this->hasAny($payload, array_merge(...array_values(self::CHEF_LEGACY_ALIASES)))) {
            $legacy = [];
            foreach (self::CHEF_LEGACY_ALIASES as $field => $keys) {
                $legacy[$field] = $this->text($payload, $keys);
            }
            $legacy['lien'] = 'Chef';
            $chef = $this->member($legacy, 'chef', $errors);
            $chef['id'] = $this->text($payload, ['chef_uuid', 'chefUuid']) ?? $this->derivedMemberId($recordUuid, 'chef');
            $chef['ordre'] = 0;
            array_unshift($members, $chef);
            array_unshift($memberPaths, 'chef');
            $chefIndexes = [0];
        }

        if ($members === []) {
            $missing[] = 'members';
        }
        if ($chefIndexes === []) {
            $missing[] = 'chef';
        }

        foreach ($members as $i => $member) {
            foreach (self::MEMBER_EXPECTED as $field) {
                if (($member[$field] ?? null) === null) {
                    $missing[] = $memberPaths[$i].'.'.$field;
                }
            }
        }

        // Colonnes « chef_* » du ménage = recopie du membre « Chef » (affichage et recherche back-office).
        $chef = count($chefIndexes) === 1 ? $members[$chefIndexes[0]] : null;
        $attributes['chef_nom'] = $chef['nom'] ?? null;
        $attributes['chef_prenom'] = $chef['prenom'] ?? null;
        $attributes['chef_sexe'] = $chef['sexe'] ?? null;
        $attributes['chef_age'] = $chef !== null ? $this->composition->age($chef) : null;
        // FORM-001 : âge du même chef, inconnu du mobile mais complété au back-office → conservé. Un âge vidé par
        // l'agent est transmis par la clé `chefAge` à null : il est effacé.
        if ($chef !== null && $attributes['chef_age'] === null && $existing !== null
            && ! $this->hasKey($payload, self::CHEF_LEGACY_ALIASES['age'])
            && [$chef['nom'], $chef['prenom']] === [$existing->chef_nom, $existing->chef_prenom]) {
            $attributes['chef_age'] = $existing->chef_age;
        }
        if ($attributes['chef_telephone'] === null && $chef !== null && ! isset($errors['chef_telephone'])) {
            $attributes['chef_telephone'] = $chef['telephone'] ?? null;
        }

        // --- Compteurs (DEC-042) -----------------------------------------------------------
        // DEC-045 (d) : nombre_handicapes = somme des membres marqués handicapés. Le nombre déclaré au niveau
        // du ménage (`handicap`) n'est qu'un repli transitoire (config census.menage.handicap_repli_declare),
        // utilisé seulement si aucun membre ne porte l'information.
        $declaredHandicapes = $this->integer($payload, ['handicap', 'nombreHandicapes', 'nombre_handicapes'], 'nombre_handicapes', $errors, 0);
        $counters = $this->composition->computeCounters($members, $declaredHandicapes);
        if ($existing !== null && $this->composition->sameComposition($members, $existing->membres()->get())) {
            // FORM-001 : compteur inconnu du calcul (âge ou handicap d'un membre non renseigné) mais complété au
            // back-office → conservé tant que la composition du ménage n'a pas changé.
            foreach ($counters as $column => $value) {
                $counters[$column] = $value ?? $existing->getRawOriginal($column);
            }
        }
        $attributes += $counters;
        if ($membersAbsent && $members === []) {
            // Fiche du back-office sans membre détaillé : identité du chef et compteurs saisis conservés.
            foreach (['chef_nom', 'chef_prenom', 'chef_sexe', 'chef_age', ...HouseholdCompositionService::COUNTERS] as $column) {
                $attributes[$column] = $existing->getRawOriginal($column);
            }
        }
        // FORM-001 : le handicap est facultatif. Seul un nombre DÉCLARÉ mais inutilisable reste à compléter (DEC-053).
        if ($declaredHandicapes !== null && $attributes['nombre_handicapes'] === null) {
            $missing[] = 'nombre_handicapes';
        }

        // DEC-085 : l'adresse est facultative, seul le quartier situe obligatoirement la fiche.
        if ($attributes['quartier_id'] === null) {
            $missing[] = 'quartier_id';
        }

        // --- Besoins prioritaires (par id uniquement) ----------------------------------------
        $priorites = [];
        $rawPriorites = $payload['priorites'] ?? $payload['priorities'] ?? [];
        if (! is_array($rawPriorites)) {
            $rawPriorites = [$rawPriorites];
        }
        foreach (array_values($rawPriorites) as $i => $value) {
            $id = $this->reference(['v' => $value], ['v'], BesoinPrioritaire::class, "priorites.$i", $errors);
            if ($id !== null) {
                $priorites[] = $id;
            }
        }

        return $this->result($attributes, $missing, $errors, $members, array_values(array_unique($priorites)));
    }

    // =====================================================================================
    // Habitat (Maison)
    // =====================================================================================

    /** Habitat : colonne → clés du corps. */
    private const MAISON_KEYS = [
        'numero_porte' => ['numero_porte', 'numeroPorte'],
        'adresse' => ['adresse'],
        'quartier_id' => ['quartier_id', 'quartierId'],
        'carre_id' => ['carre_id', 'carreId'],
        'recensement_id' => ['recensement_id', 'recensementId'],
        'reference_cadastrale' => ['reference_cadastrale', 'referenceCadastrale'],
        'titre_foncier' => ['titre_foncier', 'titreFoncier'],
        'permis_construire' => ['permis_construire', 'permisConstruire'],
        'nombre_hommes' => ['nombre_hommes', 'nombreHommes'],
        'nombre_femmes' => ['nombre_femmes', 'nombreFemmes'],
        'nombre_enfants' => ['nombre_enfants', 'nombreEnfants'],
        'annee_construction' => ['annee_construction', 'anneeConstruction'],
        'nombre_pieces' => ['nombre_pieces', 'nombrePieces'],
        'nombre_etages' => ['nombre_etages', 'nombreEtages'],
        'occupation' => ['occupation'],
        'materiau_murs' => ['materiau_murs', 'materiauMurs'],
        'materiau_toiture' => ['materiau_toiture', 'materiauToiture'],
        'materiau_sol' => ['materiau_sol', 'materiauSol'],
        'etat_general' => ['etat_general', 'etatGeneral'],
        'acces_voirie' => ['acces_voirie', 'accesVoirie'],
        'acces_internet' => ['acces_internet', 'accesInternet'],
        'proprietaire_nom' => ['proprietaire_nom', 'proprietaireNom'],
        'proprietaire_telephone' => ['proprietaire_telephone', 'proprietaireTelephone'],
        'usage_principal_id' => ['usage_principal_id', 'usagePrincipalId', 'usage_principal', 'usage'],
        'type_construction_id' => ['type_construction_id', 'typeConstructionId', 'type_construction', 'typeHabitation'],
        'statut_foncier_id' => ['statut_foncier_id', 'statutFoncierId', 'statut_foncier', 'statutFoncier'],
        'source_eau_id' => ['source_eau_id', 'sourceEauId', 'source_eau', 'accesEau'],
        'source_energie_id' => ['source_energie_id', 'sourceEnergieId', 'source_energie', 'accesElectricite'],
        'assainissement_id' => ['assainissement_id', 'assainissementId', 'assainissement', 'accesAssainissement'],
        'gestion_dechet_id' => ['gestion_dechet_id', 'gestionDechetId', 'gestion_dechet', 'gestionDechets'],
        'gps_altitude' => ['gps_altitude', 'gpsAltitude'],
    ] + self::GPS_KEYS;

    /**
     * @param  array<string, mixed>  $payload  fiche habitat (format mobile ou API)
     * @param  Maison|null  $existing  fiche déjà enregistrée que le corps met à jour (push /sync)
     */
    public function normalizeMaison(array $payload, ?Maison $existing = null): NormalizedRecord
    {
        $errors = [];
        $k = self::MAISON_KEYS;

        $attributes = [
            'numero_porte' => $this->text($payload, $k['numero_porte']),
            'adresse' => $this->text($payload, $k['adresse']),
            'quartier_id' => $this->text($payload, $k['quartier_id']),
            'carre_id' => $this->text($payload, $k['carre_id']),
            'recensement_id' => $this->text($payload, $k['recensement_id']),
            'reference_cadastrale' => $this->text($payload, $k['reference_cadastrale']),
            'titre_foncier' => $this->text($payload, $k['titre_foncier']),
            'permis_construire' => $this->text($payload, $k['permis_construire']),
            'nombre_hommes' => $this->integer($payload, $k['nombre_hommes'], 'nombre_hommes', $errors, 0),
            'nombre_femmes' => $this->integer($payload, $k['nombre_femmes'], 'nombre_femmes', $errors, 0),
            'nombre_enfants' => $this->integer($payload, $k['nombre_enfants'], 'nombre_enfants', $errors, 0),
            'annee_construction' => $this->integer($payload, $k['annee_construction'], 'annee_construction', $errors, 0),
            'nombre_pieces' => $this->integer($payload, $k['nombre_pieces'], 'nombre_pieces', $errors, 0),
            'nombre_etages' => $this->integer($payload, $k['nombre_etages'], 'nombre_etages', $errors, 0),
            'occupation' => $this->text($payload, $k['occupation']),
            'materiau_murs' => $this->text($payload, $k['materiau_murs']),
            'materiau_toiture' => $this->text($payload, $k['materiau_toiture']),
            'materiau_sol' => $this->text($payload, $k['materiau_sol']),
            'etat_general' => $this->text($payload, $k['etat_general']),
            'acces_voirie' => $this->text($payload, $k['acces_voirie']),
            'acces_internet' => $this->text($payload, $k['acces_internet']),
            'proprietaire_nom' => $this->text($payload, $k['proprietaire_nom']),
            'proprietaire_telephone' => $this->telephone($payload, $k['proprietaire_telephone'], 'proprietaire_telephone', $errors),
            'usage_principal_id' => $this->reference($payload, $k['usage_principal_id'], CategorieActivite::class, 'usage_principal_id', $errors),
            'type_construction_id' => $this->reference($payload, $k['type_construction_id'], TypeBatiment::class, 'type_construction_id', $errors),
            'statut_foncier_id' => $this->reference($payload, $k['statut_foncier_id'], TypePropriete::class, 'statut_foncier_id', $errors),
            'source_eau_id' => $this->reference($payload, $k['source_eau_id'], SourceEau::class, 'source_eau_id', $errors),
            'source_energie_id' => $this->reference($payload, $k['source_energie_id'], SourceEnergie::class, 'source_energie_id', $errors),
            'assainissement_id' => $this->reference($payload, $k['assainissement_id'], Assainissement::class, 'assainissement_id', $errors),
            'gestion_dechet_id' => $this->reference($payload, $k['gestion_dechet_id'], GestionDechet::class, 'gestion_dechet_id', $errors),
        ] + $this->gps($payload, $errors, withAltitude: true);

        $attributes = $this->keepAbsent($attributes, $payload, $k, $existing);
        // Carré connu sans quartier (ancienne API) : le quartier se lit dans le référentiel, il n'est pas deviné.
        $attributes['quartier_id'] ??= LocationConsistency::quartierOfCarre($attributes['carre_id']);

        // FORM-001 / DEC-085 : champs obligatoires du formulaire habitat. Adresse, porte, carré, foncier, eau, énergie,
        // assainissement et déchets sont facultatifs.
        $expected = ['quartier_id', 'type_construction_id', 'usage_principal_id'];
        $missing = array_values(array_filter($expected, fn ($f) => $attributes[$f] === null && ! isset($errors[$f])));

        return $this->result($attributes, $missing, $errors);
    }

    // =====================================================================================
    // Opérateur économique
    // =====================================================================================

    /** Clés du corps qui renseignent le promoteur (champs séparés, ou texte libre « promoteur »). */
    private const OPERATEUR_PROMOTEUR_KEYS = ['promoteur_nom', 'promoteurNom', 'promoteur_prenom', 'promoteurPrenom', 'promoteur'];

    private const OPERATEUR_EFFECTIF_KEYS = ['effectif', 'effectif_total', 'effectifTotal'];

    /**
     * Opérateur : colonne → clés du corps qui la renseignent (alias camelCase / snake_case). Sert à lire la
     * valeur ET, pour une mise à jour (BE-043), à savoir si le champ a été transmis.
     */
    private const OPERATEUR_KEYS = [
        'nom_commercial' => ['nomCommercial', 'nom_commercial'],
        'nom_entreprise' => ['raisonSociale', 'nomEntreprise', 'nom_entreprise'],
        'promoteur_nom' => self::OPERATEUR_PROMOTEUR_KEYS,
        'promoteur_prenom' => self::OPERATEUR_PROMOTEUR_KEYS,
        'promoteur_sexe' => ['promoteur_sexe', 'promoteurSexe'],
        'telephone' => ['telephone'],
        'telephone_secondaire' => ['telephone_secondaire', 'telephoneSecondaire'],
        'email' => ['email'],
        'adresse' => ['adresse'],
        'numero_porte' => ['numero_porte', 'numeroPorte'],
        'rccm' => ['rccm'],
        'nif' => ['nif'],
        'quartier_id' => ['quartier_id', 'quartierId'],
        'carre_id' => ['carre_id', 'carreId'],
        'categorie_id' => ['categorie_id', 'categorieId', 'categorie'],
        'secteur_id' => ['secteur_id', 'secteurId', 'secteurActiviteId', 'secteurActivite'],
        'effectif_total' => self::OPERATEUR_EFFECTIF_KEYS,
        'effectif_hommes' => ['effectif_hommes', 'effectifHommes'],
        'effectif_femmes' => ['effectif_femmes', 'effectifFemmes'],
        'effectif_permanents' => ['effectif_permanents', 'effectifPermanents'],
        'effectif_temporaires' => ['effectif_temporaires', 'effectifTemporaires'],
        'taille' => self::OPERATEUR_EFFECTIF_KEYS, // déduite de l'effectif
        'situation_fiscale' => ['situationFiscale', 'situation_fiscale'],
        'statut_local' => ['statutLocal', 'statut_local'],
        'date_creation_activite' => ['dateCreation', 'date_creation_activite'],
    ] + self::GPS_KEYS;

    /**
     * @param  array<string, mixed>  $payload  fiche opérateur (format mobile ou API)
     * @param  Operateur|null  $existing  BE-043 — opérateur déjà enregistré que la fiche met à jour (push /sync
     *                                    avec la même uuid). Un champ ABSENT du corps (aucune de ses clés
     *                                    transmise) garde alors la valeur du serveur au lieu de NULL, et n'est
     *                                    pas compté manquant s'il est connu du serveur. Un champ transmis vide
     *                                    ou null reste traité comme avant (NULL). Sans `$existing` (création,
     *                                    API /operateurs) : comportement inchangé.
     */
    public function normalizeOperateur(array $payload, ?Operateur $existing = null): NormalizedRecord
    {
        $errors = [];
        $k = self::OPERATEUR_KEYS;

        // Promoteur : champs séparés si fournis, sinon « promoteur » (texte libre du mobile) découpé au
        // premier espace (prénom puis nom, découpage historique). Un seul mot → prénom seul, nom inconnu.
        $promoteurNom = $this->text($payload, ['promoteur_nom', 'promoteurNom']);
        $promoteurPrenom = $this->text($payload, ['promoteur_prenom', 'promoteurPrenom']);
        $promoteur = $this->text($payload, ['promoteur']);
        if ($promoteur !== null && $promoteurNom === null && $promoteurPrenom === null) {
            $parts = preg_split('/\s+/', $promoteur, 2);
            $promoteurPrenom = $parts[0];
            $promoteurNom = $parts[1] ?? null;
        }

        $effectif = $this->integer($payload, $k['effectif_total'], 'effectif_total', $errors, 0);

        $attributes = [
            'nom_commercial' => $this->text($payload, $k['nom_commercial']),
            'nom_entreprise' => $this->text($payload, $k['nom_entreprise']),
            'promoteur_nom' => $promoteurNom,
            'promoteur_prenom' => $promoteurPrenom,
            'promoteur_sexe' => $this->text($payload, $k['promoteur_sexe']),
            'telephone' => $this->telephone($payload, $k['telephone'], 'telephone', $errors),
            'telephone_secondaire' => $this->telephone($payload, $k['telephone_secondaire'], 'telephone_secondaire', $errors),
            'email' => $this->text($payload, $k['email']),
            'adresse' => $this->text($payload, $k['adresse']),
            'numero_porte' => $this->text($payload, $k['numero_porte']),
            'rccm' => $this->text($payload, $k['rccm']),
            'nif' => $this->text($payload, $k['nif']),
            'quartier_id' => $this->text($payload, $k['quartier_id']),
            'carre_id' => $this->text($payload, $k['carre_id']),
            'categorie_id' => $this->reference($payload, $k['categorie_id'], CategorieOperateur::class, 'categorie_id', $errors),
            'secteur_id' => $this->reference($payload, $k['secteur_id'], Secteur::class, 'secteur_id', $errors),
            'effectif_total' => $effectif,
            // Répartition connue seulement si transmise (l'ancien code posait hommes = total, femmes = 0).
            'effectif_hommes' => $this->integer($payload, $k['effectif_hommes'], 'effectif_hommes', $errors, 0),
            'effectif_femmes' => $this->integer($payload, $k['effectif_femmes'], 'effectif_femmes', $errors, 0),
            'effectif_permanents' => $this->integer($payload, $k['effectif_permanents'], 'effectif_permanents', $errors, 0),
            'effectif_temporaires' => $this->integer($payload, $k['effectif_temporaires'], 'effectif_temporaires', $errors, 0),
            'taille' => $effectif === null ? null : $this->taille($effectif),
            'situation_fiscale' => $this->text($payload, $k['situation_fiscale']),
            'statut_local' => $this->text($payload, $k['statut_local']),
            'date_creation_activite' => $this->date($payload, $k['date_creation_activite'], 'date_creation_activite', $errors),
        ] + $this->gps($payload, $errors);

        $attributes = $this->keepAbsent($attributes, $payload, $k, $existing);
        $this->checkSecteur($attributes, $errors);

        // FORM-001 : champs obligatoires du formulaire opérateur. L'effectif le reste : il décide de la taxe
        // d'enseigne et de la taille, et la créance est figée à sa création (TaxAssignmentService).
        $expected = ['nom_commercial', 'promoteur_nom', 'quartier_id', 'categorie_id', 'effectif_total'];
        $missing = array_values(array_filter($expected, fn ($f) => $attributes[$f] === null && ! isset($errors[$f])));

        return $this->result($attributes, $missing, $errors);
    }

    // =====================================================================================
    // Outils
    // =====================================================================================

    private function result(array $attributes, array $missing, array $errors, array $members = [], array $priorites = []): NormalizedRecord
    {
        $missing = array_values(array_unique($missing));
        $attributes['est_incomplet'] = $missing !== [];
        $attributes['champs_manquants'] = $missing !== [] ? $missing : null;

        return new NormalizedRecord($attributes, $members, $priorites, $missing, $errors);
    }

    /**
     * BE-043 / FORM-001 : modification d'une fiche existante — champ ABSENT du corps (aucune de ses clés
     * transmise) = valeur brute du serveur conservée. Sans fiche existante (création) : inchangé (NULL).
     * Un carré ou un secteur conservé mais devenu incohérent avec la nouvelle localisation est abandonné.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array<int, string>>  $keys
     * @return array<string, mixed>
     */
    private function keepAbsent(array $attributes, array $payload, array $keys, ?Model $existing): array
    {
        if ($existing === null) {
            return $attributes;
        }
        $kept = [];
        foreach ($attributes as $column => $value) {
            if (isset($keys[$column]) && ! $this->hasKey($payload, $keys[$column])) {
                $attributes[$column] = $existing->getRawOriginal($column);
                $kept[$column] = true;
            }
        }

        if (isset($kept['carre_id']) && LocationConsistency::carreError($attributes['carre_id'], $attributes['quartier_id'] ?? null) !== null) {
            $attributes['carre_id'] = null;
        }
        if (isset($kept['secteur_id']) && LocationConsistency::secteurError($attributes['secteur_id'], $attributes['carre_id'], $attributes['quartier_id']) !== null) {
            $attributes['secteur_id'] = null;
            if (isset($kept['avenue_id'])) {
                $attributes['avenue_id'] = null; // l'avenue dépend du secteur
            }
        }

        return $attributes;
    }

    private function checkSecteur(array $attributes, array &$errors): void
    {
        $message = LocationConsistency::secteurError($attributes['secteur_id'], $attributes['carre_id'], $attributes['quartier_id']);
        if ($message !== null) {
            $errors['secteur_id'][] = $message;
        }
    }

    /** Téléphone facultatif : vide → NULL ; renseigné → format contrôlé, valeur conservée telle que saisie. */
    private function telephone(array $payload, array $keys, string $field, array &$errors): ?string
    {
        $value = $this->text($payload, $keys);
        if ($value !== null && ! Telephone::isValid($value)) {
            $errors[$field][] = Telephone::MESSAGE;

            return null;
        }

        return $value;
    }

    /** Membre normalisé (colonnes de membres_menage, sans id ni ordre). */
    private function member(array $raw, string $path, array &$errors): array
    {
        $member = [];
        foreach (self::MEMBER_ALIASES as $field => $keys) {
            $member[$field] = $this->text($raw, $keys);
        }

        if ($member['sexe'] !== null) {
            $sexe = strtoupper($member['sexe']);
            if (! in_array($sexe, ['M', 'F'], true)) {
                $errors["$path.sexe"][] = 'Le sexe doit valoir « M » ou « F ».';
            }
            $member['sexe'] = $sexe;
        }

        $member['telephone'] = $this->telephone($raw, self::MEMBER_ALIASES['telephone'], "$path.telephone", $errors);
        $member['age'] = $this->integer($raw, self::MEMBER_ALIASES['age'], "$path.age", $errors, 0, 130);
        $member['date_naissance'] = $this->date($raw, self::MEMBER_ALIASES['date_naissance'], "$path.date_naissance", $errors);

        if ($member['est_handicape'] !== null) {
            $bool = filter_var($member['est_handicape'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool === null) {
                $errors["$path.est_handicape"][] = 'Valeur booléenne attendue.';
            }
            $member['est_handicape'] = $bool;
        }

        return $member;
    }

    /**
     * Identifiant de membre absent du corps (mobile actuel) : uuid v5 déterministe dérivé de l'uuid de la
     * fiche et de la position, pour qu'un rejeu identique retrouve les mêmes lignes. Identifiant technique,
     * pas une donnée de recensement. NULL si la fiche n'a pas d'uuid valide (l'appelant en attribue un).
     */
    private function derivedMemberId(?string $recordUuid, string $name): ?string
    {
        if ($recordUuid === null || ! Uuid::isValid($recordUuid)) {
            return null;
        }

        return Uuid::uuid5($recordUuid, $name)->toString();
    }

    /** Premier alias présent et non vide (chaîne nettoyée), sinon NULL. */
    private function text(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }
            $value = $payload[$key];
            if ($value === null || is_array($value)) {
                continue;
            }
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** Au moins une des clés figure dans le corps, quelle que soit sa valeur (vide et null compris). */
    private function hasKey(array $payload, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                return true;
            }
        }

        return false;
    }

    private function hasAny(array $payload, array $keys): bool
    {
        foreach ($keys as $key) {
            if ($this->text($payload, [$key]) !== null) {
                return true;
            }
        }

        return false;
    }

    private function integer(array $payload, array $keys, string $field, array &$errors, ?int $min = null, ?int $max = null): ?int
    {
        $value = $this->text($payload, $keys);
        if ($value === null) {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            $errors[$field][] = 'Nombre entier attendu.';

            return null;
        }
        $int = (int) $value;
        if (($min !== null && $int < $min) || ($max !== null && $int > $max)) {
            $errors[$field][] = 'Valeur hors limites.';

            return null;
        }

        return $int;
    }

    private function decimal(array $payload, array $keys, string $field, array &$errors, ?float $min = null, ?float $max = null): ?float
    {
        $value = $this->text($payload, $keys);
        if ($value === null) {
            return null;
        }
        if (! is_numeric($value)) {
            $errors[$field][] = 'Nombre attendu.';

            return null;
        }
        $float = (float) $value;
        if (($min !== null && $float < $min) || ($max !== null && $float > $max)) {
            $errors[$field][] = 'Valeur hors limites.';

            return null;
        }

        return $float;
    }

    private function date(array $payload, array $keys, string $field, array &$errors): ?string
    {
        $value = $this->text($payload, $keys);
        if ($value === null) {
            return null;
        }
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            $errors[$field][] = 'Date invalide.';

            return null;
        }
    }

    private function gps(array $payload, array &$errors, bool $withAltitude = false): array
    {
        $gps = [
            'gps_latitude' => $this->decimal($payload, ['gps_latitude', 'gpsLatitude'], 'gps_latitude', $errors, -90, 90),
            'gps_longitude' => $this->decimal($payload, ['gps_longitude', 'gpsLongitude'], 'gps_longitude', $errors, -180, 180),
            'gps_precision' => $this->decimal($payload, ['gps_precision', 'gpsPrecision'], 'gps_precision', $errors, 0),
        ];
        if ($withAltitude) {
            $gps['gps_altitude'] = $this->decimal($payload, ['gps_altitude', 'gpsAltitude'], 'gps_altitude', $errors);
        }
        $capture = $this->text($payload, ['gps_date_capture', 'gpsDateCapture']);
        if ($capture !== null) {
            try {
                $gps['gps_date_capture'] = Carbon::parse($capture)->toDateTimeString();
            } catch (\Throwable) {
                $errors['gps_date_capture'][] = 'Date invalide.';
                $gps['gps_date_capture'] = null;
            }
        } else {
            $gps['gps_date_capture'] = null;
        }

        return $gps;
    }

    /**
     * Référentiel résolu par identifiant exact (BE-022) : valeur absente → NULL ; identifiant inconnu
     * (ou libellé) → erreur de validation, jamais de recherche approchée ni de repli `first()`.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function reference(array $payload, array $keys, string $modelClass, string $field, array &$errors): ?string
    {
        $value = $this->text($payload, $keys);
        if ($value === null) {
            return null;
        }
        if ($modelClass::query()->whereKey($value)->exists()) {
            return $value;
        }
        $errors[$field][] = 'Valeur inconnue du référentiel : transmettre l\'identifiant.';

        return null;
    }

    /** Taille d'entreprise selon l'effectif (seuils existants de EntrepriseTaille, inchangés). */
    private function taille(int $effectif): EntrepriseTaille
    {
        return match (true) {
            $effectif < 10 => EntrepriseTaille::MICRO,
            $effectif < 50 => EntrepriseTaille::PETITE,
            $effectif < 250 => EntrepriseTaille::MOYENNE,
            default => EntrepriseTaille::GRANDE,
        };
    }
}
