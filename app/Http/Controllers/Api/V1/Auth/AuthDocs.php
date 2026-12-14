<?php

namespace App\Http\Controllers\Api\V1\Auth;

/**
 * Sections de la documentation de l'API consacrées à la connexion et au compte (attributs #[Group] de Scramble).
 * Register / login par OTP d'abord, puis les autres par ordre alphabétique, avant « Événements ».
 */
final class AuthDocs
{
    public const OTP = 'Register / login par OTP';

    /** Section affichée en premier (les autres sections de connexion ont le poids 1). */
    public const OTP_WEIGHT = 0;

    public const OTP_DESCRIPTION = <<<'MD'
**Parcours principal de l'app spectateur : inscription et connexion par code SMS, sans mot de passe.**

**Spectateur déjà inscrit**
1. `POST /auth/otp` : envoyer le code.
2. `POST /auth/verify` : vérifier le code → `status: logged_in`, `token` → **connecté**, ouvrir l'accueil.

**Nouveau spectateur**
1. `POST /auth/otp` : envoyer le code.
2. `POST /auth/verify` : vérifier le code → `status: registration_required`, `registration_token` (aucun compte créé, pas encore connecté) → ouvrir l'écran « Mes informations ».
3. `POST /auth/register/complete` avec `registration_token`, `first_name`, `last_name`, `email` (facultatif) et `device_name` → compte créé, `status: logged_in`, `token` → **connecté automatiquement**, ouvrir l'accueil.

**Personnel de l'app pro (convoyeur, technicien)** : même parcours avec `audience: staff`, sans mot de passe : `POST /auth/otp` puis `POST /auth/verify` → `status: logged_in`, jeton de l'app pro.

Après `POST /auth/verify`, l'application n'a qu'un champ à tester : `data.status`. Plus tard, les informations se modifient depuis le profil avec `PUT /me/profile` (section « Mon compte »).
MD;

    public const PASSWORD = 'Connexion par mot de passe';

    public const PASSWORD_DESCRIPTION = <<<'MD'
**Spectateurs qui ont choisi un mot de passe.** Le personnel de l'app pro n'a pas de mot de passe : il se connecte par code SMS (403 `OTP_LOGIN_REQUIRED` sur ces appels).

- **Login** : `POST /auth/login` avec `phone`, `audience: customer`, `password` et `device_name`.
- **Register avec mot de passe** : `POST /auth/otp` puis `POST /auth/register`.
- **Mot de passe oublié** : `POST /auth/otp` puis `POST /auth/password/reset`.
MD;

    public const ACCOUNT = 'Mon compte';

    public const ACCOUNT_DESCRIPTION = 'Utilisateur connecté (jeton `Authorization: Bearer <token>`) : profil, informations personnelles du spectateur, déconnexion, suppression du compte.';
}
