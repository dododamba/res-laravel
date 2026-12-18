# Application de Recensement Territorial & Cartographie Socio-Économique
## 🚀 Squelette Applicatif Cible - Laravel 11 & Metronic (Bootstrap 5)

Ce répertoire contient l'ossature d'architecture cible complète migrée depuis la base **Symfony 7.1 d'origine**. Il comporte l'ensemble du socle de données, d'API mobile, de sécurité RBAC avec politiques d'accès fins, d'audit global, et d'interface d'administration sous **Laravel 11**.

---

## 🛠️ Installation & Configuration Initiale

Suivez ces étapes pour installer et initialiser le projet localement :

### 1. Pré-requis système
*   **PHP 8.4.1 ou supérieur**. `composer.json` annonce `^8.2`, mais `composer.lock` fige des paquets Symfony 8.x qui exigent PHP ≥ 8.4.1 : `composer install` échoue sur PHP 8.2/8.3 (OPS-019). Contrôle : `composer check-platform-reqs --no-dev --lock`.
*   Extensions PHP : `ctype`, `dom`, `exif`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `session`, `tokenizer`, `zlib` (exigées par `composer.lock`), `pdo_mysql` (base), `gd` ou `imagick` (images). `mbstring` doit être l'extension réelle : sans elle, un contournement local tronque les caractères accentués (OPS-012).
*   **Composer 2** (gestionnaire de dépendances PHP).
*   **MySQL 8.0+** en production, pilote `DB_CONNECTION=mysql` (jamais `mariadb`). En local, MariaDB 10.3+ convient avec ce même pilote (migrations rejouées sur MariaDB 10.11).

### 2. Installation des dépendances Composer
Dans le répertoire `laravel-app/`, exécutez la commande suivante :
```bash
composer install
```

### 3. Configuration de l'environnement (`.env`)
Dupliquez le fichier d'exemple pour créer votre fichier `.env` local :
```bash
cp .env.example .env
```
Éditez ensuite le fichier `.env` pour y renseigner vos variables d'accès à la base de données :
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=recensement_db
DB_USERNAME=votre_utilisateur
DB_PASSWORD=votre_mot_de_passe
```

Générez la clé de sécurité de l'application :
```bash
php artisan key:generate
```

### 4. Génération du Schéma SQL & Peuplement (RBAC & Paramètres)
Exécutez les migrations ordonnées, puis les seeders de référentiels (rôles et permissions, paramètres et hiérarchie géographique, tableau des taxes) :
```bash
php artisan migrate
php artisan db:seed
```
Les comptes de démonstration ne sont créés **qu'en environnement `local` ou `testing`** (garde dans `UserSeeder`, OPS-009). Dans tout autre environnement (préproduction, production), `db:seed` ne crée **aucun** compte utilisateur.

`CarreSeeder` complète à 20 carrés (« Carré 1 » … « Carré 20 ») chaque quartier **déjà présent en base** ; il ne crée aucun quartier, ne modifie aucun carré existant et peut être relancé. Pour l'exécuter seul, une fois les quartiers saisis :
```bash
php artisan db:seed --class=CarreSeeder
```

### 5. Création du super-administrateur initial
Après `db:seed` (le rôle `ROLE_SUPER_ADMIN` doit exister), créez le premier compte administrateur :
```bash
php artisan app:create-admin admin@exemple.td
```
La commande demande le prénom, le nom et le mot de passe (saisie masquée, deux fois ; 12 caractères minimum avec lettres et chiffres). Elle refuse si l'email existe déjà et n'affiche jamais le mot de passe. L'option `--password=` est réservée aux tests/CI (elle laisse le mot de passe dans l'historique du shell) : ne pas l'utiliser en production.

> Aucun mot de passe par défaut n'est documenté ni utilisable en production.

### 6. Déploiement en production
Ne pas suivre les étapes 2 à 4 telles quelles sur un serveur. Le dossier `deploy/` contient :
*   `env.production.example` : modèle complet et commenté du `.env` de production (aucun secret) ;
*   `check-production-config.php` : contrôle de la configuration (`php deploy/check-production-config.php`) ;
*   `deploy.sh`, `rollback.sh` : déploiement par versions et retour à la version précédente ;
*   `backup.sh`, `restore.sh`, `compare-db.sh` : sauvegarde, restauration sur base vide, comparaison ;
*   `apache-vhost.conf.example` (serveur cible : Apache), `crontab.example` ; `nginx.conf.example` (variante, hors cible).

Guides : `PROJECT_STABILIZATION/production/` (`LARAVEL_DEPLOYMENT_GUIDE.md`, `DATABASE_MIGRATION_PLAN.md`, `BACKUP_RESTORE.md`, `ROLLBACK.md`, `LAUNCH_CHECKLIST.md`).

---

## 🧪 Exécution de la Suite de Tests

La suite est écrite pour **PHPUnit 11** (Pest n'est pas installé). Pour l'exécuter :
```bash
php artisan test
```
Aucune préparation n'est nécessaire, même sur un clone neuf sans `.env` : `phpunit.xml` et `tests/bootstrap.php` créent une base SQLite propre à chaque processus (`storage/framework/testing/phpunit-<pid>-….sqlite`, supprimée en fin d'exécution) et fournissent une clé de chiffrement réservée aux tests. La suite n'utilise jamais la base de `.env`. Pour imposer une base de test précise : `DB_DATABASE=/chemin/base.sqlite php artisan test`.

---

## 🧭 Architecture des Dossiers Physique Livrée

*   `app/Enums/` : Les statuts métiers en Backed Enums PHP (ex: `RecensementStatut`).
*   `app/Helpers/` : Le singleton `ThemeHelper` pilotant l'affichage d'actifs Metronic.
*   `app/Http/Controllers/` : 
    *   `AbstractParameterController` : Moteur générique de 14 CRUDs.
    *   `DashboardController` : Statistiques consolidées optimisées par Cache.
    *   `MaisonController`, `RecensementController`, `OperateurController` : Enquêtes d'exploitation.
    *   `Api/v1/` : Endpoints d'API de collecte et d'authentification mobile (`SurveyApiController`, `AuthApiController`).
*   `app/Http/Middleware/` : 
    *   `AuditLogMiddleware` : Journalisation d'écriture (IP, OS, delta de données JSON).
    *   `ThemeLayoutMiddleware` : Injection d'attributs HTML de structure Metronic.
*   `app/Http/Requests/` : Les Form Requests de validations croisées complexes (`SaveRecensementRequest`).
*   `app/Models/` : Les entités et leurs relations, intégrant le scope global de cloisonnement transparent enquêteur (`UserRecordFilterScope`).
*   `app/Policies/` : Les barrières de droits fins d'accès aux instances (ex: `MaisonPolicy`).
*   `app/Services/` : Logique de provisionnement de comptes et de machines de transition d'états d'enquêtes (`AgentAccountService`, `MaisonWorkflowService`).
*   `database/migrations/` : Les schémas SQL ordonnés contournant les dépendances circulaires.
*   `resources/views/` : Les templates de présentation Blade unifiés avec Metronic.

---

Excellent codage et beaucoup de succès dans le déploiement de votre nouvelle plateforme de cartographie socio-démographique ! 🚀💻🔒🛡️🏁
