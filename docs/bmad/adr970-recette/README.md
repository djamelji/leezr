# Recette navigateur Discipline — ADR-970 (2026-12-12)

**Environnement**
- Base isolée `leezr_recette_discipline970`, créée et migrée à cette occasion, puis peuplée par `DisciplineRecetteSeeder` (comptes fictifs `*@recette-discipline.test`).
- Serveur local isolé `http://localhost:8971` : stockage séparé, file synchrone, `mail=log`, build front de production.
- DEV, ses données et ses réglages commerciaux n'ont pas été touchés.

**Mise en place** — par la RH (Rita), au travers des vraies API de sa session :
- barème confirmé (avertissement, blâme) ;
- 2 incidents qualifiés « établis », puis 2 dossiers « entretien préalable » ;
- dossier 1 : lettre de convocation **préparée seulement** ;
- dossier 2 : lettre préparée, puis **convocation remise en main propre le 11/12**.

| Vérification | Attendu | Constaté |
|---|---|---|
| Registre RH | projet interne et lettre communiquée distingués, avec la date réelle de communication | « Projet interne — non communiqué » / « Communiquée le 11 déc. 2026 » (capture 01) |
| Dossier de la personne (RH) | même distinction | identique (capture 02) |
| Salarié (Sam), son espace | seule la lettre communiquée | liste = [lettre 2] ; lettre 1 : 404 ; lettre 2 : 200 |
| Manager sans droit Discipline | registre sans lettre ; refus sans clé de permission | registre vide ; 403 « Votre rôle ne permet pas cette action… » (`access.permission_required`) |
| API RH | `communication` sur chaque document | `internal_draft` / `communicated` + `convocation` + `2026-12-11` |

Note : un appel manuel sans l'en-tête `X-Locale` reçoit la langue par défaut. Le client de l'application (`utils/api.js`) envoie toujours cet en-tête.
