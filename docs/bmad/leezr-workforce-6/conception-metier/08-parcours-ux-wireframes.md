# 08 — Parcours UX/UI cibles et wireframes [P]

Principes : l'action naît **là où la situation apparaît** (créneau, ligne de la Vue RH, mobile) ; un seul panneau pour
une journée ; les indicateurs ouvrent une action ; jamais de jargon réglementaire côté Company / Employee (l'origine
d'une règle se lit, elle ne se configure pas). Composants : stock Vuexy existant (AppDrawer, VTimeline, AppStatusChip,
champs App*, frise `_DayTimeline`) — aucun nouveau composant inventé ; un besoin non couvert est consigné
(`docs/bmad/06-ui-policy.md`).

## W1 — Menu d'un créneau (planning, vue RH, frise) — scénarios D03, D05, F01, O03
Aujourd'hui [O] `o2-menu-creneau.jpg` : « Détail de la journée · Modifier · Dupliquer · Copier · Annuler ».
```
┌ Bob Dupont · jeu. 26 · 09:00–17:00 · Quai ─────────────┐
│  Signaler                                               │
│   ○ Absent (toute la journée)                           │
│   ○ Arrivé en retard / parti plus tôt  → absence partielle │
│   ○ Sortie temporaire (interruption)                    │
│  Organiser                                              │
│   ○ Trouver un remplaçant      ○ Modifier   ○ Annuler   │
│  Voir                                                   │
│   ○ La journée de Bob (panneau W2)                      │
└─────────────────────────────────────────────────────────┘
```

## W2 — Panneau « Journée » unique (remplace : panneau d'incident, détail du jour, correction) — D01–D14, K04
```
┌ Journée de Bob — jeudi 26 novembre ─────────────────────────────── ✕ ┐
│ 09:00 ───────────12:00──12:30───────────15:00──────────17:00          │
│ Prévu   ███████████████████ pause ██████████████████████████          │
│ Réel    ███████████████████ pause ███████████  ·  ·  ·  ·  ·          │
│ Statut  travaillé 5 h 30 · manquant 2 h (15:00–17:00) à qualifier     │
│                                                                       │
│ Ce qui s'est passé : départ à 15:00 (pointage mobile)                 │
│ Qualifier les 2 h manquantes                                          │
│   (•) Absence partielle  type [Rendez-vous médical ▼]  15:00 → 17:00  │
│       Justificatif [Ajouter]   Payée ? selon le type (règle : …)      │
│   ( ) Oubli de pointage — heure réelle de départ [ 17:00 ]            │
│   ( ) Absence injustifiée                                             │
│   Motif de la décision * [                                   ]        │
│ Impact : couverture Quai 15–17 h : 3/4 · feuille : 5 h 30 travaillées │
│          + 2 h absence (rendez-vous) · paie : variable « absence h »  │
│ [ Enregistrer la décision ]              Historique ▸                 │
└───────────────────────────────────────────────────────────────────────┘
```
La frise montre que le travail effectué (09:00–15:00) **reste** (I1) ; l'absence ne couvre que le manque.

## W3 — Remplacement guidé (conserver P0/P1, ajouter le trou de couverture) — F01–F06
```
Remplacer Bob · 09:00–17:00 · Quai
 Fenêtre à couvrir : [10:00] → [17:00]     Non couvert : 09:00–10:00 (affiché en rouge)
 Candidats : Nadia ● disponible · Thomas ● repos 10 h 30 (11 h requis) ✕ · …
 [ Confirmer ]  → Bob : « absent · remplacé 10–17 » ; Nadia : créneau publié ; couverture 1/1 de 10 à 17
```

## W4 — Mobile salarié : agir sur son créneau — N01, N02, D05, C03, N04, N05
```
┌ Aujourd'hui · 09:00–17:00 · Quai ────┐
│  Pointer l'arrivée                    │
│  ─────────────────────────────────── │
│  Je serai en retard   Je ne viendrai  │
│  pas    Je pars plus tôt   Sortie     │
│  temporaire                           │
├ Ma semaine ───────────────────────────┤
│  32 h / 35 h · HS 0 · nuit 0          │
│  Soldes : CP 12 j · RTT 2 j · COR 0 h │
├ À régulariser (1) ────────────────────┤
│  Départ 15:00 → Justifier             │
└───────────────────────────────────────┘
```

## W5 — « Mes règles » (Company) — M04, M05, H07, G03
```
Mes règles de temps de travail                 Convention : IDCC 0016 (confirmée le 18/11/2026)
Thème             Valeur appliquée     Origine              Modifiable ?
Durée de référence 35 h                Loi (L3121-27)       non
Heures sup.        +25 % (8 h), +50 %  Loi, à défaut d'accord  par accord d'entreprise → [Déposer un accord]
Nuit               21:00–06:00         Loi (supplétif)      oui, dans les bornes légales → [Modifier]
Repos quotidien    11 h                Loi                  non (seulement renforcer)
Tolérance retard   5 min               Votre entreprise     oui → [Modifier]
Congés : période   1er juin–31 mai     Loi, à défaut d'accord  par accord
⚠ À compléter : majoration du travail de nuit (convention : version à valider)
```
Remplace l'actuel « Réglages détaillés » dispersé (Temps de travail & pauses, Suivi du temps) [O] `o1`.

## W6 — Contrat : « Comment travaille cette personne ? » — A01–A06
```
Régime de travail
 (•) Horaire à temps plein (35 h)   ( ) Temps partiel [ 24 ] h   ( ) Forfait heures [ 39 ] h
 ( ) Forfait jours [ 218 ] j        ( ) Conducteur (personnel roulant) — règles du transport
Classification (convention IDCC 0016) : Catégorie [Ouvrier ▼]  Groupe / coefficient [ 138M ▼]
Établissement [Entrepôt Lyon ▼]
→ Règles qui s'appliqueront : 35 h · HS par semaine · nuit 21–6 h · … (lien W5)
```

## W7 — Clôture de période (RH / paie) — L01, L06, J01
```
Clôture de novembre                           [ Préparer les variables ]
 ✓ 48 feuilles validées   ⚠ 3 feuilles non soumises (liste)   ⚠ 2 journées à qualifier
 ⚠ 4 h d'heures supplémentaires à accepter (G13)   ⚠ 1 variable sans code (absence injustifiée)
 Variables : heures normales · HS 125 % · HS 150 % · HC · nuit · dimanche · férié · absences (h/j) · compteurs
 Régularisations du mois précédent : +1 h (Bob, correction du 18/10)
```

## W8 — Platform : conventions et accords types — M01–M03
Éditeur de versions identique à « Market › Règles » [O] (proposition → validation par un second opérateur), avec en plus :
champ d'application (catégories, régimes, activité), source (IDCC, avenant, date, URL), **revue juridique** (date,
auteur, réserve), statut ; JobDomain › « Conventions suggérées » (jamais imposées).

## Écrans : conserver, fusionner, simplifier, reconcevoir
| Écran | Décision |
|---|---|
| Vue RH (cockpit) | **conserver** (P0/P1) ; « Traiter » ouvre W2 |
| Panneau d'incident + détail de journée + correction guidée | **fusionner** en W2 |
| Menu du créneau | **reconcevoir** (W1) |
| Remplacement guidé | **conserver** + trou de couverture (W3) |
| Temps & pointages | **conserver** (compteurs P1) ; ligne → W2 |
| Feuille de temps | **simplifier** : la journée = projection de W2 ; HS issues des compteurs de période |
| Réglages › Temps de travail / Suivi du temps | **fusionner** dans W5 (« Mes règles ») + formulaires bornés |
| Contrat | **reconcevoir** l'étape régime / classification (W6) |
| Préparation de paie | **reconcevoir** en clôture (W7) |
| Portail salarié | **étendre** (W4) |
| Platform Market › Règles | **conserver** ; dupliquer le modèle pour les conventions (W8) |
| Widgets supplémentaires | **aucun** nouveau widget de statut |
