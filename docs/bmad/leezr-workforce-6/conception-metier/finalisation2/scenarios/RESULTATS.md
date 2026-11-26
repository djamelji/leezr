# Recette navigateur — Finalisation 2 (clone marqué `leezr_audit_wfl1`, migration 000012 appliquée sur le clone seulement)

Jouée par `f2-recipe.mjs` et `f2-types-shots.mjs` (Playwright, Chrome). Données **fictives**, créées dans le produit par la recette. Aucune écriture sur `leezr`.

| # | Parcours (2.7) | Résultat observé |
|---|---|---|
| 1 | Types créés par la société avec leur politique | 5 types : autorisée sans justificatif, RDV facultatif à la minute, maladie obligatoire (délai 36 h = **valeur de recette**), AT, non autorisée |
| 2 | Le manager déclare pour Sal (son équipe) | 3 × 201, enregistrées tout de suite ; dimensions `authorized/not_required`, `authorized/optional`, `authorized/expected` + échéance |
| 3 | Absence de 15 min | absence partielle ; **0 débit** de compteur (écritures de trace à 0) ; ce jour-là Sal n'avait pas de créneau planifié (temps prévu 0) |
| 4 | Maladie : envoi (mobile), refus, remplacement, acceptation | `submitted` → `refused` (motif) → `submitted` → `accepted` ; le manager voit le document **sans son nom** et reçoit **403** sur son contenu |
| 4g | Prolongation par le salarié | absence liée (201), son propre justificatif `expected` |
| 5 | Échéance dépassée (commande isolée `workforce:absence-justifications`, jamais le planificateur global) | `late` (jamais « injustifiée ») → document transmis après l'échéance : `submitted`, retard conservé (`late=true`) |
| 6 | AT : dossier administratif | lieu, circonstances, déclaration notée « faite » ; échéances « non déterminables » (aucun référentiel Market publié) ; aucune transmission |
| 7 | Non autorisée → régularisée ; demande exceptionnelle | `unauthorized` → `authorized` (motifs) ; justificatif demandé → `expected` |
| 8 | Annulation après validation | 200 ; l'absence de 15 min disparaît de la journée |
| 9 | Indépendant (mobile) | « Mes absences » vide ; l'absence de Sal lui renvoie **404** |
| — | Erreurs JS / 5xx | **aucune** |

Défauts trouvés et corrigés pendant la recette :
- Un salarié voyait « Nouveau type » (le serveur exige `leave_manage`, d'où un 403) : le bouton suit désormais le droit serveur.
- Un type système (CP, maladie…) n'était pas modifiable, alors que sa **politique** appartient à la société : l'édition est ouverte. L'identité (code, nom, acquisition) reste grisée, avec une note.
- Sur mobile, le champ « Motif » de la prolongation était trop étroit.

Captures : `../captures/` (bureau, mobile, sombre ; salarié, RH, indépendant).
