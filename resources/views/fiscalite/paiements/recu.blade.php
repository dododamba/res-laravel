<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Reçu de Paiement - {{ $paiement->numero_recu }}</title>
    <style>
        body {
            font-family: 'Inter', 'Helvetica Neue', Helvetica, Arial, sans-serif;
            margin: 0;
            padding: 20px;
            color: #101B33;
            background-color: #F1F3F5;
        }
        .receipt-box {
            max-width: 800px;
            margin: auto;
            background-color: #FFFFFF;
            border: 1px solid #E2E5E9;
            border-top: 4px solid #101B33;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 1px 3px rgba(16, 27, 51, 0.04);
        }
        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            border-bottom: 2px solid #101B33;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .header-title {
            text-align: center;
        }
        .header-title h2 {
            margin: 0;
            font-size: 16px;
            text-transform: uppercase;
            color: #101B33;
        }
        .header-title h3 {
            margin: 5px 0 0 0;
            font-size: 13px;
            font-weight: 500;
            color: #5C6270;
        }
        .receipt-title {
            text-align: center;
            background: #101B33;
            color: #FFFFFF;
            border-bottom: 3px solid #F2C200;
            border-radius: 8px;
            padding: 12px;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.5px;
            margin-bottom: 25px;
        }
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 25px;
        }
        .info-box {
            background: #F1F3F5;
            border: 1px solid #E2E5E9;
            padding: 15px;
            border-radius: 10px;
        }
        .info-box h4 {
            margin-top: 0;
            margin-bottom: 10px;
            font-size: 13px;
            color: #101B33;
            border-bottom: 1px solid #E2E5E9;
            padding-bottom: 6px;
        }
        .info-row {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 6px;
            font-size: 13px;
        }
        .info-label {
            color: #5C6270;
        }
        .info-value {
            font-weight: 700;
            color: #101B33;
            text-align: right;
            font-variant-numeric: tabular-nums;
        }
        table.table-details {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 25px;
            font-variant-numeric: tabular-nums;
        }
        table.table-details th, table.table-details td {
            border: 1px solid #E2E5E9;
            padding: 10px 12px;
            text-align: left;
            font-size: 13px;
        }
        table.table-details th {
            background-color: #E8EBEF;
            color: #101B33;
            font-weight: 700;
        }
        .amount-box {
            text-align: right;
            font-size: 15px;
            font-weight: 700;
            background: rgba(30, 142, 90, 0.1);
            padding: 14px 16px;
            border: 1px solid rgba(30, 142, 90, 0.3);
            border-radius: 10px;
            margin-bottom: 30px;
            font-variant-numeric: tabular-nums;
        }
        .signatures {
            display: flex;
            justify-content: space-between;
            margin-top: 40px;
            padding-top: 20px;
        }
        .sig-block {
            width: 45%;
            text-align: center;
            font-size: 12px;
            color: #101B33;
        }
        .sig-space {
            height: 70px;
            border-bottom: 1px dashed #8A8F98;
            margin-top: 10px;
        }
        .btn-print {
            padding: 10px 20px;
            background: #101B33;
            color: #FFFFFF;
            border: none;
            border-radius: 10px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            min-height: 44px;
        }
        @media print {
            body { padding: 0; background-color: #FFFFFF; }
            .receipt-box { border: 1px solid #E2E5E9; box-shadow: none; }
            .no-print { display: none; }
        }
    </style>
</head>
<body>

<div class="no-print" style="max-width: 800px; margin: 0 auto 15px auto; text-align: right;">
    <button type="button" onclick="window.print()" class="btn-print">Imprimer ce reçu (PDF)</button>
</div>

<div class="receipt-box">
    <div class="header">
        <div>
            <strong style="font-size: 13px; color: #101B33;">RÉPUBLIQUE DU TCHAD</strong><br>
            <span style="font-size: 11px; color: #5C6270;">Unité - Travail - Progrès</span>
        </div>
        <div class="header-title">
            <h2>MAIRIE DU 3ᵉ ARRONDISSEMENT DE N'DJAMÉNA</h2>
            <h3>Direction des Services Financiers &amp; Recette Municipale</h3>
        </div>
        <div style="text-align: right;">
            <strong style="font-size: 13px; color: #101B33;">QUITTANCE DE PAIEMENT</strong><br>
            <span style="font-size: 11px; color: #5C6270;">Original Contribuable</span>
        </div>
    </div>

    <div class="receipt-title">
        REÇU UNIFIÉ DE PAIEMENT FISCAL MUNICIPAL
    </div>

    <div class="info-grid">
        <div class="info-box">
            <h4>IDENTIFICATION DU CONTRIBUABLE</h4>
            <div class="info-row"><span class="info-label">Raison Sociale :</span> <span class="info-value">{{ $paiement->taxeOperateur?->operateur?->nom_entreprise ?? $paiement->taxeOperateur?->operateur?->nom_commercial }}</span></div>
            <div class="info-row"><span class="info-label">Promoteur :</span> <span class="info-value">{{ $paiement->taxeOperateur?->operateur?->promoteur_prenom }} {{ $paiement->taxeOperateur?->operateur?->promoteur_nom }}</span></div>
            <div class="info-row"><span class="info-label">N° RCCM :</span> <span class="info-value">{{ $paiement->taxeOperateur?->operateur?->rccm ?? 'Non renseigné' }}</span></div>
            <div class="info-row"><span class="info-label">N° NIF :</span> <span class="info-value">{{ $paiement->taxeOperateur?->operateur?->nif ?? 'Non renseigné' }}</span></div>
            <div class="info-row"><span class="info-label">Quartier :</span> <span class="info-value">{{ $paiement->taxeOperateur?->operateur?->quartier?->nom ?? '-' }}</span></div>
        </div>

        <div class="info-box">
            <h4>RÉFÉRENCES DU PAIEMENT</h4>
            <div class="info-row"><span class="info-label">N° Reçu Unique :</span> <span class="info-value">{{ $paiement->numero_recu }}</span></div>
            <div class="info-row"><span class="info-label">Date du Paiement :</span> <span class="info-value">{{ $paiement->date_paiement ? $paiement->date_paiement->format('d/m/Y H:i') : '-' }}</span></div>
            <div class="info-row"><span class="info-label">Mode de Règlement :</span> <span class="info-value">{{ is_object($paiement->mode_paiement) ? $paiement->mode_paiement->value : $paiement->mode_paiement }}</span></div>
            <div class="info-row"><span class="info-label">Réf. Transaction :</span> <span class="info-value">{{ $paiement->reference ?? 'Espèces Directes' }}</span></div>
            <div class="info-row"><span class="info-label">Année Fiscale :</span> <span class="info-value">{{ $paiement->taxeOperateur?->annee_fiscale }}</span></div>
        </div>
    </div>

    <table class="table-details">
        <thead>
            <tr>
                <th>Code Taxe</th>
                <th>Désignation de la Taxe Municipale</th>
                <th style="text-align: right;">Montant Attendu</th>
                <th style="text-align: right;">Montant Réglé Ce Jour</th>
                <th style="text-align: right;">Reste à Payer</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>{{ $paiement->taxeOperateur?->taxe?->code }}</strong></td>
                <td>{{ $paiement->taxeOperateur?->taxe?->nom }}</td>
                <td style="text-align: right;">{{ number_format($paiement->taxeOperateur?->montant_attendu) }} FCFA</td>
                <td style="text-align: right; color: #1E8E5A; font-weight: bold;">{{ number_format($paiement->montant) }} FCFA</td>
                <td style="text-align: right; color: #D64545;">{{ number_format($paiement->taxeOperateur?->reste_a_payer) }} FCFA</td>
            </tr>
        </tbody>
    </table>

    <div class="amount-box">
        MONTANT NET PERÇU : <span style="color: #1E8E5A; font-size: 20px;">{{ number_format($paiement->montant) }} FCFA</span>
    </div>

    <div class="signatures">
        <div class="sig-block">
            <strong>Le Contribuable ou Son Représentant</strong><br>
            <em>Signature &amp; Empreinte</em>
            <div class="sig-space"></div>
        </div>
        <div class="sig-block">
            <strong>Pour la Recette Municipale</strong><br>
            <em>L'Agent Encaisseur / Cachet Officiel</em>
            <div class="sig-space">
                <div style="font-weight: bold; color: #101B33; padding-top: 10px;">
                    {{ $paiement->agent?->personne?->prenom }} {{ $paiement->agent?->personne?->nom }}
                </div>
            </div>
        </div>
    </div>
</div>

</body>
</html>
