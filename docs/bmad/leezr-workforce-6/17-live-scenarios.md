# Workforce 6.0 · 17 — Scénarios vivants

> Chaque scénario suit la même chaîne ([04](04-collaboration-realtime.md) §2) :
> 1. cas d'usage du module ;
> 2. transaction (agrégat + outbox) ;
> 3. bus d'événements ;
> 4. consommateurs : temps réel, projections, notifications, connecteurs.
>
> Aucun module n'a sa propre voie d'actualisation.

## 0. Schéma global

```mermaid
flowchart TB
  subgraph Acteurs["Acteurs et appareils"]
    S1["Salarié<br/>app · web · borne · QR"]
    S2["Salarié<br/>WhatsApp · Telegram"]
    M["Managers et RH<br/>web · tablette"]
    IA["Agent IA<br/>(outils Leezr, droits de l'utilisateur)"]
    EXT["Systèmes externes<br/>paie · ERP · SIRH · assistant IA externe (MCP)"]
  end
  subgraph Entrees["Entrées (adaptateurs, sans logique métier)"]
    WEB["SPA / API v1"]
    MSG["Passerelle messagerie<br/>identité vérifiée"]
    CON["Connecteurs · webhooks entrants"]
    MCP["Serveur MCP Leezr"]
  end
  subgraph Metier["Modules Workforce (cas d'usage uniques)"]
    PL["Planning"]
    TM["Temps et pointage<br/>ClockInUseCase"]
    LV["Congés"]
    DOC["Documents · Signature · Bulletins"]
    EXP["Notes de frais"]
    PAY["Pré-paie"]
  end
  subgraph Socle["Socle vivant (Core, sans métier)"]
    OUT[("Outbox<br/>seq par Company")]
    BUS["Bus d'événements"]
    LIVE["Temps réel<br/>Reverb · SSE · polling"]
    COM["Centre de communication"]
    PROJ["Projections<br/>présence · cockpit · complétude · demandes"]
    INTEG["Moteur d'intégration · webhooks"]
    AUTO["Automatisations encadrées"]
  end
  S1 --> WEB
  M --> WEB
  S2 --> MSG
  EXT --> CON
  EXT --> MCP
  IA --> WEB
  MCP --> WEB
  WEB --> Metier
  MSG --> TM
  CON --> Metier
  Metier --> OUT --> BUS
  BUS --> LIVE
  BUS --> COM
  BUS --> PROJ
  BUS --> INTEG
  BUS --> AUTO
  LIVE --> M
  LIVE --> S1
  COM --> S1
  COM --> S2
  COM --> M
  INTEG --> EXT
  AUTO --> Metier
```

## 1. Cas A — Deux managers sur le même planning

**Contexte** : Nadia et Paul, managers du site Lyon, semaine 48.

```mermaid
sequenceDiagram
  autonumber
  participant N as Nadia (navigateur A)
  participant P as Paul (navigateur B)
  participant S as Leezr (cas d'usage planning)
  participant B as Bus + Reverb
  N->>S: ouvre la semaine 48 (shifts + versions)
  P->>S: ouvre la semaine 48
  N-)B: presence join planning.lyon.48
  B-)P: « Nadia consulte cette semaine »
  B-)N: « Paul consulte cette semaine »
  par indépendants, même seconde
    N->>S: déplace shift #41 (Karim, lun) expected v12
    P->>S: modifie shift #57 (Léa, mar) expected v3
  end
  S-->>N: 200 #41 v13
  S-->>P: 200 #57 v4
  S-)B: shift.draft_changed #41 v13 (seq 1201)
  S-)B: shift.draft_changed #57 v4 (seq 1202)
  B-)P: #41 changé → la cellule de Karim clignote « par Nadia »
  B-)N: #57 changé → la cellule de Léa clignote « par Paul »
  Note over N,P: aucun blocage : ressources différentes
  N->>S: change l'horaire de #57 (Léa) expected v3 (vue figée avant l'événement)
  S-->>N: 409 {current v4, diff: 09:00→08:00 par Paul à 10:42}
  N->>N: carte de conflit : version de Paul / la mienne / annuler
  N->>S: applique la sienne expected v4
  S-->>N: 200 v5 · audit « conflit résolu par Nadia »
  S-)B: shift.draft_changed #57 v5 (seq 1203)
  B-)P: cellule de Léa mise à jour + « Nadia a remplacé votre modification » (notification)
  P->>S: Publier (aperçu basé sur les versions vues)
  S-->>P: 409 publication : 1 shift a changé depuis l'aperçu → nouvel aperçu
  P->>S: confirme le nouvel aperçu
  S-)B: shift.published ×n
  B-)N: semaine publiée par Paul
```

**Garanties** :

- Les changements indépendants ne se bloquent jamais (version par shift).
- Une écriture obsolète est refusée et expliquée, avec la valeur, l'auteur et l'heure.
- La personne dont la modification est remplacée est prévenue : aucune perte silencieuse.

## 2. Cas B — Deux RH sur la même fiche collaborateur

1. Emma et Hugo, RH, ouvrent la fiche de Karim (version 21). La présence affiche « Hugo consulte cette fiche ».
2. Hugo modifie le **téléphone** et l'enregistre (v22). Événement `employee.updated` (champs : `phone`, **sans la valeur**).
3. Chez Emma, qui édite l'**adresse** :
   - son formulaire **n'est pas écrasé** ;
   - un bandeau signale « Hugo a modifié : téléphone » ;
   - le champ téléphone est surligné et mis à jour, puisqu'Emma ne l'avait pas touché.
4. Emma enregistre son adresse avec `expected_version` 21 et la liste des champs modifiés. Le serveur fait une **fusion par champ** : comme l'adresse ne fait pas partie des changements v21 → v22, il accepte et passe en v23.
5. Si Emma avait aussi modifié le téléphone, le serveur aurait renvoyé un 409 **sur ce champ seulement**, avec un choix explicite (« garder celui de Hugo / le mien »).
6. **Données sensibles** : si un champ sensible (IBAN, NIR) a été modifié, une personne sans le droit voit « un champ protégé a été modifié », sans valeur ni ancienne valeur. La différence est filtrée par les mêmes droits que la lecture.

## 3. Cas C — Pointage par WhatsApp, présence en direct

**Préalable** : le numéro WhatsApp du salarié est **lié et vérifié**. Le salarié se lie depuis son espace par un code à usage unique ; un numéro inconnu ne peut rien faire. La Company a activé le canal (module Pointage multicanal), et Platform a configuré le fournisseur WhatsApp Business.

```mermaid
sequenceDiagram
  autonumber
  participant O as Omar (WhatsApp)
  participant W as Fournisseur WhatsApp Business
  participant G as Passerelle messagerie Leezr
  participant T as ClockInUseCase (moteur unique)
  participant B as Bus
  participant M as Manager (cockpit)
  participant E as Espace d'Omar (app)
  O->>W: « J'arrive »
  W->>G: webhook signé (message, numéro)
  G->>G: vérifie la signature, déduplique (message id), identifie Omar (numéro lié)
  G->>G: interprète l'intention : règles d'abord, IA seulement si le texte est ambigu
  alt site exige une position et aucune position reçue
    G-->>W: « Pouvez-vous partager votre position ? » (modèle approuvé)
    O->>W: partage la position
    W->>G: webhook (position)
  end
  G->>T: clockIn(employee=Omar, source=whatsapp, at=07:58, geo?, idempotency=msg_id)
  T->>T: droits, contrat, planning du jour, règles, géozone
  T-->>G: OK (TimeEntry #9001)
  T-)B: time.clocked_in (seq 3310, origin whatsapp)
  B-)M: présence 41 → 42/45 ; ligne « Omar · WhatsApp · 07:58 » ; écart au planning recalculé (prévu 08:00 → à l'heure)
  B-)E: Mon activité : « Arrivée 07:58 »
  G-->>W: « Arrivée enregistrée 07:58 ✓ — Salon Centre-ville »
  Note over B: un collègue d'une autre équipe, sans droit, ne reçoit rien
```

**Règles** :

- **Un seul moteur.** WhatsApp, Telegram, borne, QR, web et app appellent tous `ClockInUseCase`. La valeur `source` s'étend à `whatsapp`, `telegram`, `qr` et `web`.
- **Idempotence** par identifiant de message : un double envoi ne crée pas deux pointages.
- **Géolocalisation** relevée seulement au moment du pointage, uniquement si la politique du site l'exige, et affichée au salarié.
- **L'IA n'enregistre rien elle-même.** Elle interprète un message ambigu (« je suis là mais en retard, bouchons »), puis appelle l'outil de pointage avec les droits du salarié.
- **Absence d'autorisation** : la réponse est générique (« Ce numéro n'est pas reconnu »). Elle ne révèle aucune information sur la Company.

## 4. Cas IA — De la phrase au planning publié

1. **Demande en langage naturel.** Le manager tape :

   > « Semaine 48 à Lyon : 3 chauffeurs le matin 6 h-14 h du lundi au vendredi, 2 l'après-midi, 1 le samedi matin ; Karim jamais de nuit. »

2. **Extraction du modèle (IA, niveau 2).**
   - L'agent appelle l'outil `planning.parse_need`, qui renvoie un **modèle structuré** validé par schéma (sites, créneaux, effectifs, compétences, contraintes individuelles).
   - Le modèle est **affiché sous forme de formulaire** et le manager le corrige.
   - La phrase seule ne produit jamais de shifts.
3. **Génération.**
   - L'outil `planning.generate_draft` produit des **shifts en brouillon**, à partir des disponibilités, des congés approuvés, des repos et des contrats.
   - Le générateur est déterministe et ses heuristiques sont testées ; l'IA en choisit seulement les paramètres.
4. **Contrôle.**
   - `ShiftRuleValidator` vérifie **chaque** shift (repos minimal, durées, contrat, couverture).
   - Exemple : « Iván : 10 h de repos, sous le minimum fixé ».
5. **Correction assistée.**
   - L'outil `planning.propose_fixes` donne 1 à 3 options (« Iván se repose vendredi ; Sara reprend son service »).
   - **Chaque option est revalidée** avant d'être affichée comme « conforme ».
6. **Ajustement et validation.** Le manager accepte ou modifie, en glisser-déposer versionné ; les autres managers voient le brouillon évoluer en direct.
7. **Publication** : action humaine obligatoire, avec un aperçu (« 6 salariés seront prévenus »).
8. **Diffusion.**
   - Les événements `shift.published` atteignent chaque salarié dans son app ou par push (« Reçoit son créneau »).
   - Le cockpit passe à « Conforme à vos règles ».
   - Un salarié peut alors « Proposer un échange » (cas §6).

**Journal** : la proposition de l'IA, les modifications du manager et la publication portent chacune leur origine (`ai:req_…`, `user:…`).

## 5. Cas D — Un congé est approuvé

1. Le manager clique sur **Valider** dans le centre de demandes. Le cas d'usage des congés vérifie l'état (`requested`), la version et le solde, écrit le grand livre et passe en `approved` (v3).
2. Événement `leave.approved`, qui produit les effets suivants :
   - **Salarié** : décision reçue en direct dans son espace, plus une notification.
   - **Manager et autres validateurs** : la demande **disparaît de leur file**. Un second validateur qui cliquait au même moment reçoit « déjà validée par Nadia », sans double écriture.
   - **Planning** : l'indisponibilité ferme s'affiche. Les **shifts brouillons** du salarié sur la période sont marqués « en conflit avec un congé » : ils sont **revalidés**, jamais supprimés en silence. La couverture est recalculée.
   - **Pré-paie** : la variable d'absence de la période est créée ou mise à jour. Si la période est gelée, c'est une régularisation.
   - **Connecteurs** : un connecteur de congés ou de paie reçoit l'événement selon l'autorité déclarée.

## 6. Cas — Échange de créneau entre salariés

1. Luis, depuis l'app : « Je veux céder ou échanger jeudi soir ». L'assistant guidé propose les collègues **éligibles**, c'est-à-dire ceux dont le contrôle légal reste conforme et qui ont la compétence et la disponibilité.
2. Ana accepte. La règle de la Company décide de la suite :
   - **validation manager requise** : la demande passe dans la file du manager ;
   - **échange libre entre pairs conformes** : application directe.
3. À l'application, le cas d'usage vérifie les **versions des deux shifts**. Si un manager a modifié l'un d'eux entre-temps, la demande passe « à revoir », sans écrasement.
4. Événement `shift.swap_approved` : les deux salariés, les managers et la grille sont actualisés.

## 7. Cas E — Contrat signé

1. Le prestataire de signature (adaptateur existant, webhook HMAC) confirme la signature.
2. Le cas d'usage Signature archive le PDF signé et la preuve (horodatage, piste d'audit) **au coffre**, puis passe le contrat en `signed`, qui est immuable.
3. Événement `contract.signed`, avec quatre effets :
   - **dossier** : la complétude est recalculée et passe par exemple de 80 % à 100 %, en direct chez la RH qui consulte la fiche ;
   - **intégration (onboarding)** : l'étape suivante est débloquée ;
   - **RH** : notification ;
   - **cockpit** : la ligne Signature passe de « À signer » à « Signé ».

## 8. Cas F — Un système externe modifie une donnée

**Exemple** : le logiciel de paie dépose les bulletins d'octobre, puis modifie le téléphone d'un salarié.

```mermaid
sequenceDiagram
  autonumber
  participant X as Logiciel de paie
  participant C as Connecteur (adaptateur)
  participant I as Moteur d'intégration
  participant D as Cas d'usage Documents / Salarié
  participant B as Bus
  participant R as RH (cockpit)
  participant E as Salarié (portail)
  X->>C: webhook signé « payslips.available (octobre) »
  C->>I: événement vérifié (signature, anti-rejeu, dédup provider_event_id)
  I->>I: autorité : bulletins = prestataire maître ✓
  I->>C: pull des PDF (lot idempotent)
  I->>D: déposer bulletin (origin=connection:12) × 128
  D->>D: antivirus, rapprochement déterministe M5.2 (incertain → revue)
  D-)B: payslip.published ×126 · payslip.review_required ×2
  B-)E: « Votre bulletin d'octobre est disponible » (portail actualisé + notification)
  B-)R: cockpit Paie : 0 → 126 remis · 2 à vérifier
  X->>C: salarié #88 téléphone modifié
  C->>I: changement entrant
  I->>I: autorité : téléphone = Leezr maître → refus journalisé (rien n'est écrit)
  Note over I: si l'externe était maître et que Leezr avait aussi changé depuis la dernière synchronisation → conflit, file de la connexion, RH notifiée
  I-)B: integration.sync.finished (origin connection:12)
  Note over I,C: anti-boucle : les événements nés de origin=connection:12 ne repartent pas vers la connexion 12
```

**Traçabilité** : chaque écriture porte `origin=connection:12`. La fiche et le dossier indiquent « Déposé par Silae le 25/10 à 18:04 ».

## 9. Cas — Externe → API → Workforce → temps réel

1. Un ERP crée une absence par l'API : `POST /api/v1/absences` avec `Idempotency-Key`, depuis un compte de service doté du scope `absences:write`.
2. L'API appelle le **même** cas d'usage que l'interface ; le statut est « demandée », sauf politique explicite contraire.
3. Événement `leave.requested` (origin `api_client:7`) : la demande apparaît **en direct** dans la file du manager, avec le badge « via ERP Transport ».
4. La validation par le manager suit le cas D. Le webhook `leave.approved` repart vers l'ERP, puisqu'il s'y est abonné ; l'anti-boucle ne bloque pas, car l'origine de l'approbation est `user`.

## 10. Proposition de cockpit RH fidèle à la référence

Elle est détaillée en [05](05-planning-cockpit-ux.md) §3 et démontrée par le prototype `/company/design-lab/cockpit`. Les lignes reprennent les scènes 1 et 6 de la référence, mais chacune est **cliquable et opérable** sur place :

- planning ;
- signatures ;
- congés ;
- notes de frais ;
- temps ;
- paie ;
- intégrations ;
- fil d'activité.
