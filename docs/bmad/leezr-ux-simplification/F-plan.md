# F — Plan de refonte (proposé, rien n'est engagé)

Chaque lot :
- se livre et se recette seul, sur un clone neuf de l'état courant ;
- garde toutes les adresses existantes en alias ;
- ne touche ni aux contrôles serveur ni à `@core` / `@layouts` ;
- ne demande **aucune migration**, sauf mention contraire (alors avec un GO distinct).

L'ordre suit la valeur pour l'utilisateur et les dépendances.

| Lot | Contenu | Valeur | Dépend de | Taille |
|---|---|---|---|---|
| **U0** | Corrections immédiates : UX-01, 08, 11, 12, 13 (libellés), 20 | supprime des erreurs visibles | — | S |
| **U1** | Boîte « À décider » + Accueil fusionné + compteurs uniques (UX-03, 07, 23) | point d'entrée quotidien unique | U0 | M |
| **U2** | Navigation Company : groupes, suppression de la barre d'espace, Embauches et Contrats en vues de Personnes, Modules dans Réglages, espace personnel séparé (UX-02, 06, 25) | moins de menus, plus de doublon | U1 | M |
| **U3** | Fiche collaborateur recomposée + embauche dans le contexte de Personnes (UX-10, 15, 26) | une seule fiche lisible | U2 | L |
| **U4** | Temps : approbation groupée, correction en panneau, bouton « Absence » unique, incident simplifié (UX-04, 22, 27) | gain d'heures par mois | U1 | M |
| **U5** | Pré-paie à étapes (UX-05, 21) | guide la RH, supprime l'incitation à exclure | U4 | L |
| **U6** | Planning : proposition pré-remplie, calques, création depuis la cellule, remplacement depuis l'alerte (UX-14, 28) | planifier en 3 gestes | U4 | L |
| **U7** | Réglages Courant / Avancé, catalogue de modules lisible (UX-09, 19) | configuration trouvable | U2 | M |
| **U8** | Espace salarié selon le mode de suivi, mobile d'abord (UX-02, 24) | adoption par les équipes | U2 | M |
| **U9** | Platform : menu recomposé, Marchés en premier niveau, cockpit par rôle, libellés (UX-16, 17, 18) | opérateurs autonomes | — (parallélisable) | M |

## Détail

### U0 — Corrections immédiates
- **Changements** :
  - la liste des candidats au remplacement exclut le titulaire ;
  - liens profonds : `RequestsInboxController` vers le pointage, notification de justificatif vers le dossier ;
  - libellés de permissions effectives en français ;
  - clé `presence.history` ;
  - « Proposé par votre configuration Paie » au lieu du nom du module ;
  - arabe retiré du sélecteur, noms de langues dans leur propre langue.
- **Composants** : existants.
- **Risques** : faibles.
- **Acceptation** :
  - un test PHP « le titulaire n'est jamais candidat » ;
  - un E2E « Demandes › Ouvrir pointage ouvre le panneau de cet employé » ;
  - l'invariant « aucune clé i18n brute » étendu aux tiroirs ;
  - 0 permission affichée en anglais avec la locale fr.

### U1 — À décider + Accueil
- **Domaine** : un read-model `DecisionInbox` agrège les fournisseurs existants (demandes, présence, feuilles,
  justificatifs, embauches à vérifier, signatures, documents) avec **le même périmètre RBAC** que les écrans
  sources. Il fournit le compteur du menu, de l'Accueil et de la boîte.
- **UI** : liste `VDataTableServer` ou liste Vuexy existante, décision en ligne ou panneau latéral. L'Accueil est
  recomposé à partir des widgets existants (moteur de widgets ADR-741 / ADR-856).
- **Navigation** : entrée « À décider » ; Vue RH devient un alias vers l'Accueil.
- **Risques** :
  - fuite de périmètre (manager) : à prouver par test, comme B3-checkpoint ;
  - performance de l'agrégat : mesurée sur la société de 55 personnes et sur la charge M6.E.
- **Acceptation** :
  - le même nombre dans le menu, sur l'Accueil et dans la boîte, pour 6 profils ;
  - aucun élément visible hors périmètre ;
  - décider d'un congé en 1 clic depuis l'Accueil.

### U2 — Navigation Company
- **Changements** :
  - nouvelles clés dans `NavGroupRegistry` et les manifestes ;
  - suppression de `time-space-views` ;
  - routes filles de Personnes avec alias (`/company/workforce/hiring`, `/company/workforce/contracts`) ;
  - Modules dans le hub Réglages, avec un raccourci dans le menu avatar.
- **Acceptation** :
  - mêmes pages atteignables par profil qu'avant (crawl comparatif `ux-crawl.mjs`), sans nouveau 403 ;
  - aucune barre qui répète le menu (test invariant) ;
  - salarié : ni « Temps & pointages » de gestion, ni « Employé » dans son espace.

### U3 — Fiche collaborateur
- **Changements** :
  - en-tête : identité, statut, poste et fonctions, contrat, suivi du temps avec sa source, accès ;
  - 4 onglets + Historique ;
  - « Activités exercées » déduites des fonctions (lecture) ; la donnée existante est conservée sans réécriture ;
  - complétude « bloquante » contre « facultative » ;
  - embauche ouverte dans Personnes, sans changement de page.
- **Données** : aucune migration ; on recompose des read-models existants (`PersonFileReadModel`).
- **Acceptation** :
  - chaque information apparaît **une fois** (test sur le texte rendu) ;
  - ajouter une fonction en 4 interactions ;
  - « dossiers incomplets » ne compte que les manques bloquants.

### U4 — Temps
- **Serveur** : route `POST timesheets/approve-batch`, qui réutilise le use case par feuille dans une boucle
  transactionnelle par feuille. Les contrôles de périmètre et de permission restent par feuille ; la réponse est
  détaillée par feuille (approuvée ou refusée avec motif).
- **UI** :
  - sélection et « Valider les feuilles sans anomalie (N) » ;
  - panneau de feuille et panneau de journée avec correction ;
  - bouton « Absence » adaptatif ;
  - motif d'incident pré-rempli.
- **Acceptation** :
  - 48 feuilles sans anomalie approuvées en 2 interactions ;
  - une feuille hors périmètre est refusée individuellement (test) ;
  - correction d'un pointage depuis À décider en 4 interactions.

### U5 — Pré-paie à étapes
- **UI** : `AppStepper` (préréglage form-wizard) sur la page de période, en 5 étapes (D § 6). Corrections en
  panneau : rémunération, contrat, statut, génération et approbation groupée (U4).
- **Serveur** : état « à recalculer », qui se calcule à la lecture (feuille, contrat ou statut modifié après
  `computed_at`), sans migration.
- **Règles R1.1 inchangées** : exclusion prouvée, quatre yeux, heures à décider, consentement d'export.
- **Acceptation** :
  - période Atelier R11 menée de bout en bout sans quitter la page ;
  - société de 55 personnes : chaque manque mène à sa correction en 1 clic ;
  - « Exclure » n'est jamais le lien principal ;
  - aucun contournement R1.1 rouvert (rejeu des scénarios `r11-recipe.mjs`).

### U6 — Planning
- **Changements** :
  - « Préparer la semaine » ouvre une proposition (semaine type, sinon semaine précédente) ;
  - calques absences, couverture et conformité ;
  - menu de cellule à 2 entrées ;
  - alerte « à couvrir » avec « Remplacer » ;
  - « Création en lot » et les modèles passent dans ⋯.
- **Acceptation** :
  - semaine type publiée en 3 interactions ;
  - remplacement en 3 interactions depuis l'alerte ;
  - pas de régression des E2E M6.D / M6.E ;
  - charge de 100 personnes mesurée.

### U7 — Réglages
- **Changements** :
  - hub « Courant / Avancé » ;
  - Paramètres RH éclaté dans les sections ;
  - Types d'absence, Rôles et Champs à un seul endroit, avec des liens contextuels ⚙ depuis les espaces ;
  - catalogue de modules : Actifs / Disponibles / Sur devis / Bientôt ;
  - fin d'assistant « où retrouver les réglages ».
- **Acceptation** :
  - chaque réglage a une seule adresse canonique (les autres sont des alias) ;
  - la recherche du hub trouve 100 % des réglages.

### U8 — Espace salarié
- **Changements** : Aujourd'hui, Planning, Absences, Documents, Profil. Action de tête selon le mode effectif
  (Pointage, Déclaration, Forfait) ; variante indépendant.
- **UI** : le tiroir Vuexy suffit. Une barre basse demande une décision (D-UX-3) et une consignation dans
  `06-ui-policy.md`.
- **Acceptation** :
  - 4 profils (pointage, déclaration, forfait, indépendant) sur mobile, en clair et en sombre ;
  - action principale visible sans défilement ;
  - aucune page de gestion atteignable.

### U9 — Platform
- **Changements** :
  - sections OFFRE / RÉGLEMENTATION / ACCÈS ;
  - Marchés en premier niveau avec Règles & conventions ;
  - un seul niveau d'onglets dans Paramètres ;
  - doublon Supervision / Santé supprimé ;
  - cockpit par permissions ;
  - clés techniques repliées (super-admin).
- **Acceptation** :
  - un opérateur de gouvernance arrive sur un tableau de bord utile ;
  - un Market est ouvert en 2 clics ;
  - 0 clé brute visible pour un opérateur non super-admin.

## Composants réutilisables à établir une fois
- **Ligne de décision** (avatar, sujet, contexte, action principale, secondaire), utilisée par l'Accueil, À décider,
  la fiche et la paie.
- **Panneau de personne-jour** (prévu / pointé / écart / absence / correction), utilisé par le Planning, Temps,
  À décider et la paie.
- **Bandeau d'état système** unique.
- **Écran à étapes** (`AppStepper`) pour la paie et l'embauche.

## Risques transverses
- **Régression E2E** : environ 200 specs reposent sur les `data-test` actuels. Il faut les conserver ou migrer les
  specs dans le même lot.
- **RBAC** : toute agrégation (U1, U4) repasse par les politiques existantes, avec un test de périmètre par profil.
- **Habitudes** : les alias évitent les liens cassés. Prévoir une note « ce qui a changé » dans le centre d'aide.
- **Dette de vocabulaire** : trancher les termes (Pointage / Déclaration / Forfait ; Poste / Fonction) avant U3 et U4.

## Décisions demandées avant tout GO
- **D-UX-1** : « À décider » en entrée de premier niveau (recommandé) ou dans ÉQUIPE.
- **D-UX-2** : Modules dans Réglages (recommandé) ou maintien en entrée principale (ADR-782).
- **D-UX-3** : barre de navigation basse pour le salarié sur mobile, ce qui ajoute une UI absente du stock Vuexy
  (oui ou non).
- **D-UX-4** : « Activités exercées » déduites des fonctions (recommandé) ou conservées comme saisie.
- **D-UX-5** : l'arabe est retiré du sélecteur jusqu'à sa traduction (recommandé).
- **D-UX-6** : ordre des lots. Recommandé : U0 → U1 → U4 → U5 → U2 → U3 → U6 → U7 → U8, et U9 en parallèle.
