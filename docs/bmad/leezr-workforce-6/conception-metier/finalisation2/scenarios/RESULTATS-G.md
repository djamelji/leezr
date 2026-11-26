# Campagne G — finition fonctionnelle (clone marqué `leezr_audit_wfl1`, reconstruit à neuf)

**Chaîne de préparation**, dans l'ordre :
1. `l2-fixture` ;
2. métiers Restauration et Coiffure créés **dans le navigateur** par un administrateur Platform (`gov-mgr@`) ;
3. `cu-fixture` (Bistrot FR, Salon FR, Services GB) ;
4. `l2-recipe` (fonction « Formateur interne » ajoutée dans l'interface) ;
5. `g-recipe.mjs`, `g-multifunction.mjs`, `g-gb-probe.mjs`.

Aucune écriture sur `leezr`.

| Parcours | Résultat | Preuve |
|---|---|---|
| **C1** Création **dans le panneau** de 3 types par le propriétaire (facultatif, non requis, obligatoire 30 h — valeur de recette, prolongeable) | **Fonctionnel** (après correction d'un 500) | 201 ×3 ; politique relue côté serveur |
| **C2** Le manager déclare 15 min sur « Formation (jours) » | **Fonctionnel** | incompatibilité expliquée, enregistrement bloqué, types adaptés proposés ; suggestion choisie → 201 ; « obligatoire, 30 h » affiché pour l'arrêt |
| **C3** Conséquences des 15 min | **Fonctionnel** | journée : prévu 480, absences 15, rien à qualifier ; planning : fenêtre 10:00–10:15 ; disponibilité indisponible 10:00–10:15, occupée (son créneau) l'après-midi ; aucun débit de compteur |
| **C4** Salarié sur mobile : Mes absences → **vrai champ fichier** → prolongation par le **vrai formulaire** | **Fonctionnel** | 201 `submitted` ; prolongation 201 (absence liée du 12 au 14/12) |
| **D1** RH distincte (`rh-nopay@`) | **Fonctionnel** | lit et accepte le justificatif ; le manager reçoit 403 sur le contenu ; la RH sans paie reçoit 403 sur la pré-paie |
| **D2** Notification au manager **dans le navigateur** (détection isolée, jamais le planificateur global) | **Fonctionnel** | la cloche de `manager@` affiche « Collab Interne : Arrivée non constatée — créneau du 26 nov. à 08:00 » |
| **D3** Collab Interne, livreur et formateur | **Fonctionnel** | 2 créneaux publiés (livraison 07–11, formation 13–16) = 420 min ; absence journée → 420 min d'absence, rien à qualifier, indisponible sur les deux créneaux. Un créneau de formation après la fin programmée de la fonction est refusé, avec son motif |
| **D4** Restauration (106) et Coiffure (107) | **Fonctionnel** | types présents, 15 min = 201 ; aperçu de clôture **bloqué** (période de référence et report non validés) |
| **D4** Market incomplet (GB, 109) | **Partiel** | voir sous le tableau |
| **D5** Pré-paie avec anomalie bloquante, puis clôture | **Fonctionnel** | voir sous le tableau |
| **B** Aperçu de clôture des congés (société 1) | **Fonctionnel / bloqué volontairement** | « 3 personne(s) perdraient 60 jour(s) » ; opération refusée tant que les règles ne sont pas validées |
| Erreurs JS / 5xx | — | **aucune** |

**Détail D4 GB.**
- À la création, Workforce a été refusé pour ce Market, mais une ligne de cache « activé » est restée **sans raison d'activation**. Résultat : l'API répond « module non actif » alors que la base indique « activé ». C'est une **incohérence produit (P2)**.
- Après activation explicite sur le clone :
  - le décompte en jours est signalé `days_counting_not_published` ;
  - la pré-paie et les congés sont des modules non actifs ;
  - la simulation C4 répond sans erreur mais ne calcule personne, **sans dire pourquoi**.
- Le refus explicite n'est donc que partiel.

**Détail D5.**
1. La validation est refusée : « absences sans décision d'autorisation (1) ».
2. La décision est prise dans le dossier d'absence, puis la pré-paie est recalculée et validée.
3. Export (clôture), puis réouverture refusée : « Période déjà exportée ».
4. L'historique contient 8 décisions.

**Défauts trouvés et corrigés pendant la campagne.**
- **Création d'un type « sans acquisition » depuis le panneau → 500.** Droit annuel vide écrit en `NULL` dans une colonne `NOT NULL`. Défaut antérieur (ADR-550), corrigé et testé.
- **Absence à l'heure sur un type explicitement décompté en jours** : refusée par le serveur et expliquée dans la boîte de dialogue, qui propose des types adaptés. Jamais convertie en journée.
