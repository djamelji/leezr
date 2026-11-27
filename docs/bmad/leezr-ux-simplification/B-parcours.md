# B — Carte des parcours utilisateurs (actuel → cible)

## Méthode

Les parcours sont rejoués par de vrais clics dans Chrome (Playwright) sur le clone marqué `leezr_audit_ux1`. Le
compteur (`scenarios/jlib.mjs`) totalise les clics, saisies, écrans distincts (adresse et titre du panneau ouvert)
et retours arrière. Traces : `traces/j01.json`, `traces/jall-*.json`, `traces/jmore.json`.

- **Mesuré** : les actions réellement rejouées jusqu'au point indiqué.
- **Complété** : la suite est décrite d'après les écrans observés (par exemple la checklist d'intégration de la fiche)
  quand le parcours dépend d'un tiers (la recrue, le prestataire de signature) ou d'une donnée absente du clone. C'est
  signalé à chaque fois.

« Interactions » = clics + saisies. Cibles : estimations de conception, à vérifier en recette après la refonte.

## Synthèse

| # | Parcours | Point de départ actuel | Interactions actuelles | Écrans | Retours / recherches | Cible |
|---|---|---|---|---|---|---|
| 1 | Recruter et configurer un salarié | Équipe › Personnes › Ajouter | 12 pour envoyer le dossier (mesuré), **≥ 35 au total** (complété) | 3 puis ≥ 6 | 4 changements d'espace | **≈ 15**, 1 assistant + validation |
| 2 | Ajouter « formateur » à un chauffeur | Équipe › Personnes | 10 (mesuré) | 3 | 1 recherche | **4** |
| 3 | Planifier une équipe (semaine) | Planning › Préparer ma semaine | 3 pour atteindre le choix + 5 points de départ (mesuré) | 3 | — | **3** (proposition pré-remplie, puis publier) |
| 4 | Absence de 15 min / plusieurs jours | Absences › Déclarer | 11 (mesuré) | 1 | — | **8**, depuis la cellule du planning |
| 5 | Remplacer immédiatement | Planning › menu du créneau | 5 + 3 menus ouverts à tort (mesuré) ; **le titulaire est proposé en 1ᵉʳ candidat** | 2 | 3 essais | **3**, depuis l'alerte de couverture |
| 6 | Examiner un justificatif | Absences › Justificatifs & dossiers | 3 pour ouvrir le dossier (mesuré) | 3 | notification → liste | **2**, notification → dossier |
| 7 | Corriger un pointage | Demandes › Ouvrir | 2 + recherche de la ligne + 4 (mesuré) | 3 | 1 recherche | **4**, correction dans le panneau |
| 8 | Traiter un incident de présence | Demandes › Traiter | 4 (mesuré) | 2 | incidents visibles dans 4 écrans | **3**, une seule boîte |
| 9 | Approuver les feuilles de temps | Temps › Feuilles de temps | **4 par feuille**, pas d'action groupée (mesuré) ; 53 brouillons | 2 par feuille | 1 aller-retour par feuille | **2 pour toutes les feuilles sans anomalie** + les exceptions |
| 10 | Préparer et exporter la pré-paie | Préparation de la paie | 2 pour ouvrir ; puis allers-retours Paie ↔ Temps ↔ Fiche (complété, recette R11) | ≥ 5 | **≥ 4 allers-retours** | **1 écran à étapes**, corrections en panneau |
| 11 | Configurer les modes de suivi | Réglages › Paramètres RH › Suivi du temps | 3 (règle par poste) + 4 par exception (fiche › Temps) | 2 espaces | 2 vocabulaires | **3**, un seul écran poste + exceptions |
| 12 | Activer un module et ses dépendances | Modules | Activer → devis → confirmer → Configurer → assistant ; réglages ensuite dans Réglages | 3 + assistant | 1 changement d'espace | **même nombre d'étapes**, sans quitter l'assistant |
| 13 | Configurer un Market et ses règles (Platform) | Paramètres › International › Marchés | 6 (mesuré) | 4 | 2 menus (Paramètres + Référentiels) | **2**, une entrée « Marchés » |

## Détail des parcours

### 1. Recruter et configurer un salarié — propriétaire
- **Actuel (mesuré, `j01`)** :
  - Personnes › « Ajouter une personne » › choix « Embauche complète / Ajout rapide », puis **redirection vers une
    autre page** (Embauches).
  - Étape 1 : 5 champs (prénom, nom, e-mail, date, poste).
  - Étape 2 : 26 éléments proposés (11 informations et 5 pièces visibles d'un coup), dont « Proposé par le module
    Workforce Payroll ».
  - Étape 3 : « Finalité », « Base juridique », e-mail de vérification, validité du lien, puis 3 boutons de sortie
    (« Compléter sur place », « Créer le lien », « Envoyer par e-mail »).
  - Résultat mesuré : 8 clics et 4 saisies pour envoyer le dossier.
- **Suite (complétée d'après la fiche)** :
  - la recrue complète par lien et code ;
  - la RH vérifie dans Embauches › dossier, puis finalise ;
  - la fiche affiche « Intégration 4/5 » : contrat (onglet Documents & contrats › Ajouter un contrat), signature,
    accès, premier créneau (Planning), suivi du temps (onglet Temps & absences › Modifier le réglage de pointage) ;
  - au total, 4 espaces différents (Personnes, Embauches, fiche × 3 onglets, Planning), soit au moins 35 interactions.
- **Informations à rechercher** : le poste (qui conditionne les pièces), le modèle de contrat, la règle de suivi du
  temps du poste. Rien de cela n'est rappelé à l'étape où il faut le décider.
- **Cible** : un seul assistant « Embaucher » en 4 étapes, sur l'ADR-796 existant :
  1. personne et poste ;
  2. contrat et rémunération, pré-remplis depuis le poste et la convention ;
  3. suivi du temps et accès, hérités du poste et modifiables ;
  4. dossier de la recrue, avec une seule question : sur place ou par lien.

  La base juridique se déclare une fois dans Réglages › Confidentialité ; l'assistant rappelle seulement la finalité.
  Le premier créneau est proposé à la finalisation (« Ajouter au planning de la semaine du 7 déc. ? »). Environ
  15 interactions, sans quitter l'assistant.

### 2. Ajouter une fonction de formateur à un chauffeur
- **Actuel (mesuré, `jall 02`)** : Personnes › recherche « Bob » › ligne (aperçu) › ouvrir la fiche › onglet
  « Informations & emploi » › « Ajouter une fonction » › choisir la fonction, la date « À partir du », la case
  permanente, la prime facultative et le motif › Enregistrer. Cela fait 8 clics et 2 saisies.
- **Problème de compréhension** : le même onglet présente **trois notions** :
  - « Poste métier » (contrat) ;
  - « Activités exercées » (cases Conduite, Exploitation, Encadrement) ;
  - « Fonctions » (datées, avec prime).

  Un responsable ne sait pas laquelle utiliser pour « Bob donne aussi des formations ».
- **Cible** : l'en-tête de la fiche affiche « Chauffeur · + Formateur interne (depuis le 1 déc.) » avec un bouton
  « + Fonction ». La boîte de dialogue reprend le même formulaire en 3 champs visibles (fonction, date, permanente) ;
  la prime et le motif sont dans « Plus d'options ». « Activités exercées » devient une conséquence affichée de la
  fonction, pas une saisie séparée. 4 interactions.

### 3. Planifier une équipe
- **Actuel (mesuré, `jall 03`)** :
  - Planning › « Préparer ma semaine » › 5 points de départ (reprendre la semaine précédente, copier une autre semaine,
    appliquer une semaine type, partir des modèles, partir de zéro) › « Semaines types »…
  - La page compte 451 boutons, 4 vues, 5 indicateurs, une barre de conformité, une palette de modèles, une bande de
    couverture, « Création en lot » et « Nouveau créneau ».
- **Cible** : « Préparer la semaine » ouvre directement une **proposition** (la semaine type si elle existe, sinon la
  semaine précédente) en brouillon. Les écarts sont affichés : absents connus, personnes sans contrat, couverture,
  conformité. L'action principale est « Publier N créneaux ». Les autres points de départ restent dans un lien
  « Changer de point de départ ». 3 interactions pour le cas courant.

### 4. Déclarer une absence de 15 minutes ou de plusieurs jours
- **Actuel (mesuré, `jmore 04`)** : Absences › « Déclarer une absence » › collaborateur › onglet Heures › date, de,
  à › type › motif › justificatif facultatif › Déclarer. 1 écran, 11 interactions. **C'est bon.**
- **Défauts** :
  - « Nouvelle demande » et « Déclarer une absence » sont côte à côte, sans explication de la différence ;
  - la déclaration ne se lance pas depuis la cellule du planning, là où le manager constate l'absence.
- **Cible** : un seul bouton « Absence ». Le formulaire se règle selon qui agit : un salarié fait une demande, un
  responsable fait une déclaration. Il s'ouvre aussi depuis la cellule du planning, avec la personne et la date
  pré-remplies. 8 interactions.

### 5. Remplacer immédiatement un salarié
- **Actuel (mesuré, `jmore 05`)** :
  - « Trouver un remplaçant » n'apparaît que dans le menu d'un créneau dont le titulaire est absent ; il a fallu ouvrir
    3 menus de créneaux avant de le trouver.
  - **Défaut réel** : la liste des candidats affiche le titulaire absent lui-même (Djamel), « Disponible », coché en
    premier. Le serveur refuse ensuite : « Le remplaçant doit être une autre personne que le titulaire » (capture
    `j05-end.jpg`).
- **Cible** :
  - l'alerte « 56 à couvrir » (planning, Accueil) liste les créneaux non assurés, avec « Remplacer » sur chacun ;
  - la confirmation d'une déclaration d'absence propose « 2 créneaux à couvrir — Trouver un remplaçant » ;
  - les candidats excluent le titulaire et sont triés par disponibilité, poste et heures déjà planifiées.

  3 interactions.

### 6. Examiner un justificatif
- **Actuel (mesuré, `jall 06`)** : Absences › onglet « Justificatifs & dossiers » › « Dossier » : 3 clics. La
  notification envoyée à la RH renvoie à la liste, pas au dossier.
- **Cible** : le justificatif reçu apparaît dans la boîte « À décider ». La notification ouvre le dossier ; la pièce,
  la règle du type d'absence et les actions Accepter / Refuser / Demander une autre pièce sont sur le même panneau.
  2 interactions.

### 7. Corriger un pointage
- **Actuel (mesuré, `jall 07`, `07b`)** :
  - Depuis Demandes, « Ouvrir » mène à Temps › Présences, filtré sur la **date** seulement. Il faut retrouver la
    personne, puis « Corriger le pointage » (arrivée, départ, motif) et « Appliquer ».
  - Directement : Temps › Présences › Corriger, soit 3 clics, mais il faut connaître la date.
- **Cible** : « Corriger » ouvre le panneau de la journée de la personne (prévu / pointé / écart), avec la
  correction et le motif sur place. 4 interactions, aucune recherche.

### 8. Traiter les incidents de présence
- **Actuel (mesuré, `jall 08`)** :
  - Demandes › « Traiter » ouvre un panneau clair (prévu, pointé, règle appliquée). On choisit la qualification, on
    saisit un motif obligatoire, puis on enregistre.
  - **Défaut** : la clé brute `presence.history` s'affiche.
  - Les incidents apparaissent aussi dans Accueil, Vue RH et Temps › Aujourd'hui, avec des compteurs différents.
- **Cible** : une seule boîte « À décider » avec un seul compteur. Le motif est pré-rempli selon la qualification
  choisie (« Retard justifié — transport ») et reste modifiable. Une décision groupée est possible pour les incidents
  identiques d'une même journée. 3 interactions.

### 9. Approuver les feuilles de temps
- **Actuel (mesuré, `jall 09`)** :
  - Temps › Feuilles de temps (53 brouillons, 2 soumises) › filtre Soumises › ouvrir › Approuver. Cela fait 4 clics par
    feuille, **sans sélection multiple ni action groupée** (aucune route d'approbation groupée côté serveur).
  - Demandes permet « Valider » en ligne, mais sans voir le contenu.
  - Pour 55 personnes, il faut compter au moins 220 actions pour le cycle génération → soumission → approbation →
    verrouillage (déjà relevé par l'audit ADR-910), partiellement réduites par « Générer les feuilles manquantes » et
    « Verrouiller les feuilles approuvées » côté paie.
- **Cible** : « Valider la semaine de l'équipe ». Les feuilles **sans anomalie** sont approuvées d'un geste, avec
  leur liste et le total d'heures affichés avant confirmation. Les feuilles avec écart ou heures à qualifier restent
  une par une, dans un panneau (pas une page). 2 interactions pour le lot + 2 par exception.

### 10. Préparer et exporter une période de pré-paie
- **Actuel (mesuré à l'ouverture, `jall 10` ; suite d'après la recette ADR-910 R11)** :
  - Paie › période : « 55 attendus · 0 calculés · 55 manquants ».
  - Chaque ligne dit « Faites approuver puis verrouiller les feuilles de ces jours ». La seule action en ligne est
    « Exclure ».
  - Il faut aller dans Temps (générer, faire soumettre, approuver), dans la fiche (rémunération manquante :
    36 personnes sur leezr), revenir, puis calculer et décider des heures non valorisées.
  - À la fin, la boîte de dialogue de conséquences, puis l'export.
  - Au moins 4 allers-retours. « Calculer brut→net », « Recalculer », « Simuler sur la période » et « Basculer »
    s'affichent au même niveau que l'action principale.
- **Cible** : un écran à étapes (préréglage `AppStepper` / form-wizard existant) :
  1. **Effectif** : qui est attendu, ce qui manque par personne, la correction en panneau (rémunération, contrat,
     statut) ;
  2. **Temps** : feuilles à générer, à approuver ou à verrouiller, en lot ;
  3. **Heures à décider** : transmettre ou reporter ;
  4. **Contrôle** : calcul, écarts avec le mois précédent ;
  5. **Export** : conséquences, puis export ou export partiel.

  « Exclure » n'est proposé que dans l'étape 1, et seulement avec une preuve. Les actions techniques vont dans un menu
  « ⋯ ».

### 11. Configurer les modes de suivi des collaborateurs
- **Actuel (mesuré, `jall 11`)** :
  - Règle par poste : Réglages › Paramètres RH (page sous `/workforce/settings`) › onglet « Suivi du temps » (« 0/5
    poste(s) avec leur propre règle · 1 exception »).
  - Exception individuelle : fiche › Temps & absences › « Modifier le réglage de pointage » ou « Définir une
    exception ».
  - Le vocabulaire varie : « Pointage horaire », « Déclaration des heures », « Suivi journalier », « Suivi de charge »,
    « Décompte en heures », « Politique « Déclaration » — exception individuelle ».
- **Cible** : un seul tableau « Suivi du temps » (lignes = postes, colonne = mode, puis la liste des exceptions
  individuelles avec leur motif et leur date). La fiche affiche le mode effectif et sa source (« hérité du poste
  Chauffeur » ou « exception depuis le 16 nov. »). 3 modes nommés de la même façon partout : **Pointage**,
  **Déclaration**, **Forfait jours**.

### 12. Activer un module et gérer ses dépendances
- **Actuel (mesuré et lu dans le code)** :
  - Modules › carte › Activer › devis, qui sépare les modules demandés, ajoutés par dépendance et déjà actifs
    (ADR-807) › confirmer › « Configurer » › assistant (ADR-803).
  - Les réglages du module restent ensuite ailleurs : Réglages › Paramètres RH, Absences › Types d'absence.
  - Dans le clone, aucun module inclus n'est activable pour la société 1. « Gestion de flotte » est une option « En
    préparation » visible mais non activable.
  - Les compteurs « 7 activés · 15 inclus · Tous (24) · Options (1) · Hors offre (1) » ne s'additionnent pas comme un
    lecteur l'attend.
- **Cible** : la carte du module montre ce qu'il apporte et ce qu'il active avec lui. Après activation, l'assistant
  se termine par « Où retrouver ces réglages » (lien direct). Les modules « en préparation » ne sont pas proposés à
  la vente (ADR-566 : pas de coquille vendable) ; ils sont au plus listés en « Bientôt ».

### 13. Configurer un Market et ses règles (Platform)
- **Actuel (mesuré, `jall 13`)** : Paramètres › onglet International › sous-onglet Marchés › ligne France ›
  `/platform/markets/FR` (5 onglets : Général, Statuts juridiques, Langues, Règles, Entreprises) › Règles. Les
  conventions et référentiels sont lus ailleurs : Référentiels Workforce › Conventions, en lecture seule, qui renvoie
  vers « Market › Règles ». Cela fait 6 clics, 4 écrans et 2 entrées de menu.
- **Cible** : une entrée « Marchés » (section RÉGLEMENTATION). Le marché réunit Général, Statuts juridiques, Langues,
  **Règles et conventions** (avec l'état de relecture et le second opérateur), Jours fériés et Entreprises.
  Référentiels Workforce devient l'onglet « Catalogue produit » du même espace (lecture seule). 2 clics.
