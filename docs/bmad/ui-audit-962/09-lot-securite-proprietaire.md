# 09 — Lot de sécurité « périmètre des écritures » : à arbitrer par le propriétaire

> Préparé le 2026-12-09. Rien n'est en PROD. Tout est sur `dev`, testé. **La promotion vers `main` / PROD est la décision du propriétaire.**

## 1. Ce qui est corrigé (DEV)

À l'intérieur d'une même entreprise, certaines écritures vérifiaient le **droit d'agir** mais pas le **périmètre de la personne visée**. Un manager d'équipe pouvait agir sur des salariés qui ne sont pas les siens. L'isolation entre entreprises n'a jamais été en cause.

| ADR | Commit | Écritures corrigées | Avant | Après |
|---|---|---|---|---|
| 962.12 | bfdac5eb | modifier un salarié ; créer, activer ou annuler son contrat | 201 hors équipe | 403 |
| 962.13 | 2c59964e | départ (terminate), champs complémentaires, liaison de compte ; créneaux : créer, créer en lot, modifier, supprimer, annuler, dupliquer, copier la semaine | 200 / 201 hors équipe ; la copie de semaine copiait toute l'entreprise | 403 ; la copie se limite au périmètre |
| 962.15 | bb35ef65 | annuler / rétablir une opération de planning après réduction du périmètre | 200 | 403 |

Preuves :
- Pour chaque trou, un test de refus échoue sans le correctif et passe avec (`Adr767SecurityHardeningTest`, `Adr96213WritePerimeterTest`).
- Des tests positifs vérifient que l'équipe du manager, les RH et le propriétaire gardent leurs droits.
- L'isolation entre entreprises est testée.
- Suites planning, contrats et congés au vert. La suite complète passe à chaque lot.

Risque de la promotion : un profil d'équipe qui agissait hors de son équipe reçoit désormais un refus. C'est l'effet voulu. Aucune migration, aucune donnée modifiée.

**Décision demandée : GO / NO GO pour promouvoir 962.12, 962.13 et 962.15 en PROD, comme correctif de sécurité, indépendamment des lots UI.**

## 2. Deux politiques à décider (rien n'est changé tant que vous n'avez pas tranché)

### A — Dossiers d'embauche (`onboarding-files`)
- **Aujourd'hui :** quiconque a `workforce.manage` lit et modifie **tous** les dossiers d'embauche de l'entreprise, même sans `workforce.view`. Ces dossiers contiennent des données personnelles (pièces d'identité, coordonnées, contrat proposé).
- **Proposition :** réserver les dossiers d'embauche aux profils RH « entreprise entière » (`workforce.view` + `workforce.manage`, ou propriétaire). Un manager d'équipe ne voit que les dossiers des personnes qui rejoindront son équipe, quand ce rattachement est connu.
- **Effet :** aucun pour les RH ni pour le propriétaire. Un rôle personnalisé « manage sans view » perd l'accès.

### B — Ajuster son propre solde de congés
- **Aujourd'hui :** le périmètre « congés » inclut soi-même. Un détenteur de `workforce.leave_manage` peut donc ajuster **son propre** solde. L'opération est journalisée.
- **Proposition :** interdire l'auto-ajustement. Le refus explique : « Un autre gestionnaire doit ajuster votre solde ». Le propriétaire reste autorisé, avec journalisation, car dans une TPE il est souvent seul.
- **Effet :** un RH unique, non propriétaire, ne peut plus corriger son propre solde ; le propriétaire le fait.

### C — `time_manage` (pour mémoire, pas de changement proposé)
Il couvre toute l'entreprise pour les pointages, mais seulement l'équipe pour les déclarations de journée et les prestations. Ce n'est pas un trou : la règle stricte s'applique. L'harmoniser serait un changement fonctionnel. **Recommandation : conserver.**

### D — Le paquet de droits « Gestion RH » ne voit personne (constaté en recette C-024 P2)
- **Constat :** le paquet `workforce.hr_management`, présenté comme « Full HR access: employees, contracts, compensation, sensitive data », donne `workforce.view`, les contrats, la rémunération et les données sensibles. Il ne donne ni `workforce.manage` ni `workforce.view_all`. Or la règle de périmètre (ADR-767/817) ne rend un profil « entreprise entière » qu'avec `view` + `manage` ou `view_all`. Un rôle construit avec ce seul paquet voit donc son équipe seulement, souvent vide pour un RH, alors qu'il peut gérer contrats et salaires. Le rôle RH de recette était exactement dans ce cas ; je l'ai complété sur le clone uniquement.
- **Proposition :** ajouter `workforce.view_all` (lecture de tous les dossiers) au paquet « Gestion RH ». Ajouter aussi `workforce.manage` si l'intention « Full HR access » inclut la modification des fiches (recommandé, sinon le paquet gère des contrats de salariés dont il ne peut pas modifier la fiche).
- **Effet :** élargissement d'accès pour les nouvelles attributions du paquet. Les rôles déjà configurés ne changent pas (règle des paquets). **Décision du propriétaire.**
