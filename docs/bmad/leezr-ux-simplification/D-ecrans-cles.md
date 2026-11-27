# D — Conception des écrans clés (wireframes textuels)

Conventions :
- `[Bouton]` = action principale (une seule par écran), `(bouton)` = secondaire, `⋯` = menu d'actions rares ;
- `▸` = section repliée par défaut (présentation progressive) ;
- `⚠` = information de sécurité ou de conformité, **jamais repliée**.

Composants : uniquement le stock existant (cartes Vuexy, `VDataTableServer`, tiroir, `AppStepper`, `VTimeline`,
chips, `App*`). Toute pièce manquante est signalée.

---

## 1. Accueil Company (fusion Accueil + Vue RH)

```
┌ Bonjour Djamel · vendredi 27 nov. · Leezr Logistics                      (Ajouter ▾) ┐
│ ⚠ Détection automatique arrêtée : retards et absences non relevés. (Voir)            │  ← une seule fois, ici
├──────────────────────────────── À DÉCIDER (11) ──────────────┬── L'ÉQUIPE AUJOURD'HUI ─┤
│ ● Congé Bob Dupont 25–27 juin            [Valider] (Refuser) │ Attendus 7 / 55         │
│ ● Pointage resté ouvert — Yanis 3 nov.   (Corriger)          │ Présents 0 · Retard 0   │
│ ● Feuille Marc 26 oct.–1 nov. · 40 h     (Voir) [Valider]    │ Absents 1 · À couvrir 2 │
│ ● Retard Yanis 14 oct. · 60 min          (Qualifier)         │ (Ouvrir le planning)    │
│   … Tout voir (11)                                           │                         │
├──────────────────────────────── ÉCHÉANCES ───────────────────┴─────────────────────────┤
│ Paie novembre : 55 attendus · 52 sans feuille approuvée → (Préparer)   J-3              │
│ 8 signatures en attente · 11 intégrations à compléter · 1 expédition à affecter          │
├──────────────────────────────── MOI ▸ ──────────────────────────────────────────────────┤
│ Prochain créneau 08:45–17:30 · [Pointer l'arrivée]                                       │
└─────────────────────────────────────────────────────────────────────────────────────────┘
```
- **Visible** : ce qui demande une décision, l'équipe du jour, les échéances datées, et « Moi » en dernier.
- **Action principale** : la première décision. « Ajouter ▾ » regroupe personne, créneau, absence, document.
- **Interactions** : chaque ligne se décide sur place, ou ouvre un panneau latéral. Jamais de changement de page pour
  une décision simple.
- **Rôles** :
  - manager : le périmètre de son équipe ;
  - paie : les échéances de paie en tête ;
  - salarié : l'écran Employé (§ 9).
- **Une seule source de compteurs** : 11 partout (menu, Accueil, boîte). Fin du 31 / 11 / 61.

## 2. Fiche collaborateur

```
┌ ← Personnes   Bob Dupont · CDI 35 h · Chauffeur + Formateur interne      [Actions ▾] ┐
│ Direction · resp. Manon · Accès actif (Chauffeur) · Suivi : Pointage (hérité du poste)│
│ ⚠ Statut à confirmer (freelance sans contrat cohérent)          (Confirmer)           │  ← si applicable
│ Intégration 4/5 : reste « Signature du contrat »                 (Relancer)           │  ← disparaît à 5/5
├ Aperçu │ Emploi & contrat │ Temps & absences │ Documents │ Historique ────────────────┤
```
- **Aperçu** : la semaine de la personne (planning, pointé, écart), les absences à venir, le solde de congés, les
  pièces manquantes, les dernières décisions. Chaque bloc a son action (« Programmer », « Déclarer une absence »,
  « Demander la pièce »).
- **Emploi & contrat** :
  - Emploi : poste, fonctions datées (+ Fonction), service, responsable, établissement ;
  - Contrat : en vigueur, avenants, rémunération ;
  - Cadre de travail : régime, convention, catégorie ; « à confirmer » en tête.
  - ▸ Informations personnelles, avec le compteur « 2/6 obligatoires » sur l'onglet. Les données sensibles (NIR, IBAN)
    restent masquées.
- **Temps & absences** :
  - mode de suivi effectif et sa source, avec « Définir une exception » ;
  - historique du mode ▸ ;
  - feuilles de temps, absences et soldes.
- **Documents** : pièces, contrats signés, bulletins.
- **Historique** : journal unique (actes, décisions, changements de statut).
- **Accès** : passe dans l'en-tête (chip « Accès actif · rôle » → menu Suspendre / Changer de rôle / Réinitialiser).
  Les permissions effectives restent consultables en ▸, **en français**.
- **Supprimé** : la répétition du suivi du temps et de l'emploi dans trois onglets, et la notion séparée « Activités
  exercées » (déduite des fonctions).

## 3. Planning

```
┌ Planning · semaine du 23 nov.   ◀ ▶ (Aujourd'hui)   Semaine|Jour|Postes|Mois   [Préparer la semaine] ⋯ ┐
│ 55 personnes · 11 planifiées · 34 sans créneau · ⚠ 8 alertes  (Voir)      Calques : ☑Absences ☑Couverture ☐Conformité │
│ Rechercher…   Équipe ▾   Filtres ▾                                                                │
├─────────────────────────────────────────────────────────────────────────────────────────────────┤
│ grille (identique à aujourd'hui)                                                                  │
│ cellule absente : barrée + « À couvrir » → clic = (Trouver un remplaçant) direct                   │
│ cellule vide : clic = créer un créneau / déclarer une absence (menu contextuel 2 entrées)          │
└─────────────────────────────────────────────────────────────────────────────────────────────────┘
Panneau latéral « 8 alertes » : créneaux à couvrir (Remplacer), conflits (Voir), conformité (Voir la règle)
```
- **Supprimé** :
  - la barre d'espace (Planning / Temps / Absences / Mon activité) ;
  - la bande « Modèles » permanente, qui passe dans « Préparer la semaine › Changer de point de départ » ;
  - « Création en lot », qui passe dans ⋯ ;
  - la bande de conformité, qui devient un calque et un compteur d'alertes.
- **Une seule entrée pour créer** : la cellule ou « Préparer la semaine ».
- **Conservé** : les 4 vues, le regroupement, l'annulation et le rétablissement, la publication.
- **Couverture, absences et conformité** sont des calques sur la même grille, pas cinq panneaux.

## 4. Absences

```
┌ Absences                                   (Exporter) ⚙ Régler les types   [Absence] ┐
├ Absences & demandes │ Justificatifs │ Soldes ──────────────────────────────────────────┤
│ Filtres : À décider · À venir · En cours · Passées      Personne… Type ▾ Période ▾       │
│ Bob Dupont  Congés payés 25–27 juin  3 j  En attente    [Valider] (Refuser)             │
│ Sal Arie    Absence autorisée 24 nov. 10:00–10:15  Déclarée par Djamel   (Dossier)      │
│ Hugo Petit  Arrêt maladie 16–20 nov.  ⚠ justificatif attendu J+2   (Relancer) (Dossier) │
└──────────────────────────────────────────────────────────────────────────────────────────┘
Dossier (panneau) : pièce + aperçu · règle du type (justificatif, délai, validation) · décision
                    [Accepter] (Refuser) (Demander une autre pièce) · historique · rappels
```
- **Une liste unifiée** de demandes et de déclarations, avec l'état du justificatif dans la ligne (aujourd'hui, il
  n'est visible que dans le dossier).
- **[Absence]** : un seul bouton, formulaire Journée / Plusieurs jours / Heures, qui fait une demande ou une
  déclaration selon le rôle.
- Le calendrier devient le calque « Absences » du Planning. Les types d'absence vont dans Réglages (lien ⚙).

## 5. Temps et pointages

```
┌ Temps            (Exporter)                        [Valider les feuilles de la semaine (48)] ┐
├ Aujourd'hui │ Présences │ Feuilles de temps ───────────────────────────────────────────────────┤
│ Feuilles : Brouillon 53 · Soumises 2 · Approuvées 0 · Verrouillées 4    Personne… Période ▾   │
│ ☐ Yanis Moreau  26 oct.–1 nov.  Prévu 35 h · Constaté 40 h · ⚠ 5 h au-delà du seuil (Voir)   │
│ ☐ Marc Olivier  26 oct.–1 nov.  Prévu 35 h · Constaté 35 h · sans écart                       │
│ [sélection] (Approuver) (Rejeter)                                                              │
└──────────────────────────────────────────────────────────────────────────────────────────────┘
Panneau « Voir » : grille journalière + Approuver / Rejeter / Régénérer, sans quitter la liste.
Présences : clic sur une ligne = panneau Journée (prévu / pointé / écart) + (Corriger) avec motif.
```
- **Action groupée** sur les feuilles sans anomalie. Il faut une route serveur
  `POST timesheets/approve-batch` : même contrôle de périmètre et de permission par feuille, refus détaillé par
  feuille, sans migration.
- Le salarié ne voit plus cette page (§ 9).

## 6. Préparation de paie (écran à étapes)

```
┌ Paie · novembre 2026                       Étape 2/5                ⋯ (Recalculer, Simuler, Basculer C4) ┐
│ ① Effectif ✓  ② Temps ●  ③ Heures à décider  ④ Contrôle  ⑤ Export                                       │
│ ⚠ Montants indicatifs, à valider par votre gestionnaire de paie. Aucune transmission aux organismes.     │
├───────────────────────────────────────────────────────────────────────────────────────────────────────────┤
│ ② Temps — 52 personnes sans feuille verrouillée                                                           │
│   (Générer les 52 feuilles manquantes)   puis   en attente d'approbation : 48 sans anomalie [Approuver]   │
│   4 avec écart → liste, panneau par personne                                                               │
│   [Verrouiller les feuilles approuvées et continuer]                                                       │
└───────────────────────────────────────────────────────────────────────────────────────────────────────────┘
```
- **① Effectif** : « 55 attendus » ventilés par cause (sans rémunération 36, sans feuille 2, statut à confirmer 1).
  Correction en panneau (rémunération, contrat). « Exclure (avec preuve) » est **en dernier** dans le menu de la ligne,
  jamais en lien principal.
- **③ Heures à décider** : la quantité, la raison de la non-valorisation, les variables manquantes, puis Transmettre /
  Reporter (règles R1.1 inchangées).
- **④ Contrôle** : le total, l'écart avec le mois précédent, les lignes bloquées.
- **⑤ Export** : la boîte de dialogue de conséquences existante, et l'export partiel étiqueté.
- Les règles serveur R1.1 sont inchangées : l'écran ne fait que les ordonner.

## 7. Paramètres RH (Réglages › Travail & RH)

```
Réglages
├ Courant                                    ├ Avancé et réglementaire ▸
│ Entreprise : profil, établissements        │ Convention & cadre de travail (règles « à revoir »)
│ Organisation : services, postes, fonctions │ Politiques de temps (seuils, repos, pauses)
│ Équipe : rôles & accès, informations       │ Paie : variables, C4, organismes
│   demandées                                │ Confidentialité : finalités, base juridique, durées
│ Temps : semaine, suivi du temps par poste  │ API, intégrations, signature électronique
│ Absences : types, justificatifs, validation│ Automatisations
│ Documents : types, modèles                 │
│ Modules & abonnement                       │
```
- « Courant » = ce qu'un responsable modifie dans l'année. « Avancé » = réglementaire ou technique, avec statut
  (« à revoir », « validé par … le … »). Les avertissements de conformité restent visibles des deux côtés.
- Chaque page de réglage a un seul niveau d'onglets. Paramètres RH (5 onglets) est éclaté dans ces sections.

## 8. Platform — tableau de bord et gestion

```
┌ Cockpit · Bonsoir Djamel                                                     ┐
│ À traiter : 2 propositions de règle à relire (second opérateur) · 3 tickets  │
│ 1 paiement en échec · 2 entreprises en fin d'essai                            │
├ Santé : file OK · planificateur ARRÊTÉ ⚠ · antivirus ABSENT ⚠ ────────────────┤
├ Indicateurs : MRR · entreprises actives · inscriptions (tendances)           │
└───────────────────────────────────────────────────────────────────────────────┘
Marchés › France : Général · Statuts juridiques · Langues · Règles & conventions · Jours fériés · Entreprises
  Règles & conventions : tableau (règle, valeur, date d'effet, statut : à revoir / proposée / validée, relecteur)
                         [Proposer une modification] → validation par un second opérateur (inchangé)
```
- Le tableau de bord se compose selon les permissions (opérateur support : tickets ; gouvernance : propositions et
  catalogue ; finance : paiements).
- Les états critiques du système (planificateur, antivirus) apparaissent ici, une fois, pour l'opérateur.

## 9. Espace salarié (mobile)

```
┌ Aujourd'hui · ven. 27 nov.            ┐
│ 08:30–17:00 · C2.3 recette            │
│ [Déclarer ma semaine]  (mode Décl.)   │  ou [Pointer l'arrivée] / [Confirmer ma journée]
│ ⚠ 1 pièce à fournir (Fournir)          │
│ Cette semaine : 22 h 30 déclarées     │
│ Congés : 0 j utilisable · +2,08 j en cours (projection) │
└───────────────────────────────────────┘
Planning · Absences · Documents · Profil
```
- Une seule action en tête, selon le mode effectif. « Mon activité » (3,8 hauteurs d'écran, 9 sections) est
  découpé entre Aujourd'hui, Planning et Absences.
- Contraste, cibles tactiles d'au moins 44 px et mode sombre sont à vérifier sur chaque écran.
