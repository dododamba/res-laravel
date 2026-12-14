<?php

/*
|--------------------------------------------------------------------------
| Proxys de confiance (OPS-017)
|--------------------------------------------------------------------------
|
| Lu par Illuminate\Http\Middleware\TrustProxies (repli `config('trustedproxy.proxies')`).
|
| En production l'application est servie derrière un proxy inverse qui termine le TLS
| (https://3eme-ndj.td). Sans proxy de confiance déclaré, Laravel ignore les en-têtes
| X-Forwarded-* : il croit être servi en http (liens, formulaires et redirections générés en
| http://), et voit l'adresse du proxy comme adresse de TOUS les clients (une seule file de
| limitation de débit pour tout le monde, journal d'audit sans adresse réelle).
|
| TRUSTED_PROXIES (fichier .env) :
|   - non défini / vide : aucun proxy de confiance (défaut sûr ; application exposée en direct) ;
|   - liste d'adresses ou de plages CIDR séparées par des virgules, ex. « 127.0.0.1,10.0.0.0/8 » ;
|   - « * » : fait confiance à l'adresse appelante, quelle qu'elle soit. À n'utiliser que si
|     l'application n'est JAMAIS joignable sans passer par le proxy (sinon un client peut
|     falsifier son adresse et le schéma avec X-Forwarded-For / X-Forwarded-Proto).
|
*/

$proxies = trim((string) env('TRUSTED_PROXIES', ''));

return [

    'proxies' => $proxies === '' ? null : $proxies,

];
