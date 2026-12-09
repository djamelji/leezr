# Hotfix sécurité Platform — ADR-962.39 (rôles et comptes super administrateur)

**Statut** : corrigé et testé sur DEV. **Mise en PROD : décision du propriétaire** (aucun GO donné).

## Le défaut (existe en PROD aujourd'hui)
Un compte Platform avec seulement `manage_platform_users` pouvait :
1. se donner (ou donner à un autre) le rôle `super_admin` — création et modification d'un membre ;
2. modifier l'e-mail d'un super administrateur puis prendre son compte via « mot de passe oublié » ;
3. supprimer un super administrateur (s'il en restait un autre).
Un compte avec `manage_roles` pouvait ajouter n'importe quelle permission à **son propre rôle**.
La protection « dernier super administrateur » n'était pas verrouillée (deux retraits simultanés pouvaient passer).
Les changements de rôles et de permissions n'étaient pas tracés dans le journal d'audit (seuls nom / e-mail l'étaient).

## Ce que fait le correctif (côté serveur — l'écran ne fait que suivre)
| Garantie | Règle |
|---|---|
| Attribution | changer des rôles exige `manage_roles` (ou super admin) ; donner / retirer `super_admin` exige d'être super admin |
| Auto-attribution | personne ne change ses propres rôles (sauf super admin) ; un éditeur de rôles ne modifie pas les permissions d'un rôle qu'il détient et n'accorde jamais une permission qu'il n'a pas ; clé `super_admin` réservée |
| Comptes super admin | e-mail et suppression d'un super admin : par un super admin seulement |
| Dernier super admin | vérifié sous verrou (`lockForUpdate`) dans la même transaction que le changement, à la modification et à la suppression |
| Audit | création / modification / suppression d'un membre : rôles avant / après ; création / modification d'un rôle : permissions avant / après |
| Chemins couverts | `POST/PUT/DELETE /platform/platform-users`, `POST/PUT /platform/roles` ; autres écritures de rôles = commandes artisan serveur (non exposées) ; « visibilité du thème » ne touche que les rôles Company |

## Périmètre strict (fichiers serveur)
- `app/Modules/Platform/Users/PlatformRoleAssignmentPolicy.php` (nouveau)
- `app/Modules/Platform/Users/Http/UserController.php`
- `app/Modules/Platform/Roles/UseCases/UpsertPlatformRoleUseCase.php`
- `tests/Feature/Adr962H51PlatformRoleEscalationTest.php` (7 tests)
Les écrans (`access/_UsersTab.vue`, `users/[id].vue`) ne sont pas nécessaires à la sécurité ; ils évitent seulement de proposer une action refusée.

## Retour arrière
Aucune migration, aucune donnée modifiée. Retour = revenir à la version précédente de ces 3 fichiers PHP (revert du commit). Effet du retour : le défaut réapparaît.

## Vérification PROD recommandée (lecture seule, à lancer par le propriétaire)
```
php artisan tinker --execute='foreach (\App\Platform\Models\PlatformRole::where("key","super_admin")->first()->users as $u) echo $u->id," ",$u->email," ",$u->pivot->created_at,"\n";'
```
Puis dans le journal d'audit Platform (Accès › Journal d'audit, périmètre « Équipe Leezr ») : actions `platform_user.updated` / `platform_user.created` sur des comptes qui ont aujourd'hui `super_admin`. Toute attribution non attendue → retirer le rôle et changer le mot de passe du compte concerné.
