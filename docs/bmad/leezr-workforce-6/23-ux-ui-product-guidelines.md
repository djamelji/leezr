# Workforce 6.0 · 23 — Direction UX/UI produit (Platform · Company · Employee)

> **Consolidation du 2026-11-23.** Ce document **n'introduit aucun nouveau design system**.
>
> - Il s'appuie sur la bibliothèque Leezr 5.0 existante (`resources/js/components/app/`, ADR-855), les cartes `lzr-card` (ADR-741), le moteur de widgets (ADR-856 et 857), Vuexy et Vuetify, et les directions Platform V35 et Company V22.
> - Les wireframes sont **textuels**. Ils ne sont complétés par un prototype que si une interaction ne peut pas être représentée autrement.
> - Les prototypes existants (`/company/design-lab/{planning,cockpit,integrations}`) restent des **simulations** identifiées.

## 1. Direction visuelle

| Principe | Application |
|---|---|
| **Calme et dense, sans surcharge** | Une page = une question métier (« Qui travaille cette semaine ? », « Qu'est-ce qui attend ma validation ? »). Les chiffres clés passent par `AppStatStrip` et `AppKpiTile`, le détail dans `lzr-card`. Pas de tableau quand une liste à actions suffit. |
| **Couleur = sens** | Couleur par poste ou activité dans le planning ; statut par `AppStatusChip` ; la couleur primaire est réservée à l'action principale. Contraste AA (ADR-743). |
| **Action là où l'on regarde** | Valider, refuser, relancer, ouvrir se font **sur la ligne**. Un tiroir latéral (`AppDrawer`) pour l'édition contextuelle, une boîte de dialogue (`AppDialog`) **seulement** pour une confirmation sensible. |
| **Origine visible** | Toute valeur effective dit d'où elle vient : « hérité du poste Chauffeur », « contrat + avenant A1 », « déposé par Silae ». |
| **Le vivant, sans bruit** | Indicateur discret en en-tête ; un changement distant met brièvement en évidence l'élément modifié, sans animation permanente ni recharge de la page. |
| **Inspiration TramitApp, identité Leezr** | Même lisibilité (grille, codes courts, fil d'activité, cartes de transition d'état), avec la typographie, les tokens, les rayons et l'ombre douce de V22. Aucun emprunt graphique. |

## 2. Composants à réutiliser (pas de nouveau composant de base)

| Besoin | Composant existant |
|---|---|
| En-tête de page, titre, actions | `AppPageHeader`, `AppPageHero` (accueils) |
| Chiffres clés | `AppStatStrip`, `AppKpiTile`, `AppMetricHelp` |
| Widgets du cockpit | `AppWidgetShell` + moteur de widgets (`batchResolve`, disposition recommandée) |
| Flux en direct | `AppLivePanel` |
| États | `AppStatusChip`, `AppStatusText`, `AppAccessState`, `AppEmptyState`, `ErrorState` (core), `VSkeletonLoader` |
| Navigation de page | `AppTabFamily`, `AppSectionNavigation` (fiche), `AppSegmented` (modes de vue) |
| Réglages | `AppSettingsGroup`, `AppSettingRow` (valeur effective + origine + « Rétablir »), `AppFormSection` |
| Édition | `AppDrawer` + `AppDrawerTitle`, formulaires `App*` (`AppTextField`, `AppSelect`…) |
| Confirmation | `AppDialog` (sensible uniquement) |
| Listes volumineuses | `VDataTableServer` + `TablePagination` (convention), `VDataTableVirtual` ou `VVirtualScroll` pour la grille de planning |

**Seuls trois composants métier sont à créer**, et ils sont spécifiques au besoin :

- `LiveIndicator` : les quatre états du §6 ;
- `ConflictResolver` : comparaison et choix ;
- `OriginBadge` : l'origine d'une valeur effective.

Ils sont assemblés à partir de composants Vuetify, sans toucher à `@core` ni à `@layouts`.

## 3. Trois expériences

| Espace | Pour qui | Promesse | Ne doit jamais |
|---|---|---|---|
| **Platform** (V35) | Opérateurs de l'éditeur | Gouverner, publier, superviser sans voir les données RH | Administrer les salariés à la place des Companies ; afficher l'identité ou le contenu RH dans la supervision |
| **Company** (V22) | Gérant, RH, managers | Exploiter Workforce sans expertise | Montrer un réglage avancé dans un écran quotidien ; redemander une donnée connue |
| **Employee** (V22, mobile d'abord) | Salariés | Faire ses démarches en un ou deux gestes | Ressembler à un back-office réduit |

## 4. Navigation

### 4.1 Company (confrontée aux groupes de manifestes : [22](22-company-configuration-simplicity.md) §3)

```text
ÉQUIPE            Personnes · Postes & organisation
WORKFORCE         Vue RH · Planning · Temps & présences · Congés & absences · Demandes & validations
ADMINISTRATION RH Contrats & avenants · Documents & signatures · Préparation de la paie
INTÉGRATIONS      (une entrée, onglets : Mes connexions · Catalogue · Accès API · Webhooks · Historique · Erreurs et conflits)
RÉGLAGES          … · Réglages RH (Temps de travail · Suivi du temps · Congés · Validations)
```

Chaque entrée dépend du module actif, du plan et du droit. Un groupe d'une seule entrée s'affiche à plat.

### 4.2 Employee : « Mon espace »

L'existant est conservé : `workforce-me` et `/profile/space` (ADR-769). La structure cible :

```text
Accueil (aujourd'hui) · Planning · Pointage* · Demandes · Documents
  * absent si la politique effective est « sans pointage individuel »
  Demandes = congés, échanges, corrections, notes de frais (si module)
  Documents = à signer, bulletins, contrat et avenants, autres
```

- **Sur mobile** : barre d'onglets en bas (5 entrées maximum), grandes zones tactiles (≥ 48 px), action principale toujours visible.
- **Sur ordinateur** : les mêmes entrées dans le menu latéral, groupe `personal`.

## 5. Cinq parcours quotidiens

| Parcours | Gestes | Détail |
|---|---|---|
| **Pointer** (salarié, mode A) | **1** | Accueil → bouton « Arrivée » (grand, contextuel : « Arrivée · prévu 07:00 »). Si la politique l'exige, la position est demandée une fois, et un refus reste possible selon la politique. Confirmation inline « Arrivée 06:58 ✓ ». Le manager voit la présence en direct. |
| **Demander un congé** (salarié) | **2-3** | Demandes → « Congé » → choix des dates sur calendrier, avec le solde affiché et l'impact (« il vous restera 12 j ») → Envoyer. Suivi « En attente · Nadia » ; décision reçue en direct et par notification. |
| **Changer de créneau** (salarié) | **3** | Planning → appui sur le créneau → « Céder / Échanger » → l'assistant ne propose **que des collègues éligibles** → Envoyer. Le collègue accepte d'un geste ; le manager valide si la politique l'exige. |
| **Créer un avenant** (RH) | **4** | Fiche → Contrat → « Nouvel avenant ▾ » (type) → tiroir pré-rempli avec la situation à la date (`before`), seuls les champs modifiés sont à saisir → aperçu des effets (planning, pointage, paie) → « Envoyer en signature ». |
| **Connecter un prestataire** (administrateur) | **Assistant en 7 étapes**, la plupart en un clic | Intégrations → Catalogue → fournisseur → **Autoriser** (OAuth ou identifiants, champ masqué) → **flux disponibles** (uniquement ceux vérifiés) → **droits et sens** (Leezr → prestataire, maître, données partagées, aucune donnée sensible par défaut) → **Tester** (sans effet) → **Activer** → **Surveiller** (carte de la connexion) |

## 6. Vivant et conflits dans l'interface

### 6.1 États affichés

| État | Où | Rendu |
|---|---|---|
| En direct | En-tête de l'écran collaboratif | Point vert « En direct » (seulement si transport ouvert, battement récent et séquence continue) |
| Synchronisation en cours | En-tête | Point animé « Synchronisation… » |
| Modification enregistrée | Près de l'élément | « Enregistré · 10:42 » (texte discret, 3 s), jamais une notification flottante pour une action banale |
| Autre utilisateur actif | En-tête + élément | Avatars des personnes présentes ; contour de l'élément qu'un collègue modifie |
| Modification distante arrivée | Élément | Mise en évidence 2-3 s, avec « par Paul » ; **la saisie locale en cours n'est jamais écrasée** : un bandeau « Paul a modifié X » apparaît à la place |
| Conflit à résoudre | Tiroir `ConflictResolver` | Deux colonnes « Sa version (Paul, 10:42) / La vôtre », champ par champ ; choix « Garder la sienne / Garder la mienne / Combiner » quand c'est sûr ; texte sans jargon (« Paul a modifié ce créneau pendant que vous le changiez ») |
| Connexion interrompue | Bandeau | « Connexion perdue : les données peuvent être périmées. Publier et valider sont suspendus. » |
| Données potentiellement périmées | Bandeau | « Actualisé il y a 2 min » ; bouton « Actualiser » |
| Reconnexion réussie | Inline | « Reconnecté · 3 changements appliqués » |

**Règle** : toute opération sensible est **revalidée par le serveur**, même affichée « En direct ».

## 7. Écrans prioritaires : wireframes Company

### W1 — Planning collaboratif

```text
┌ Planning ─ Semaine 48 ◀ ▶ ─ [Lyon ▾] [Livraison ▾] [Tous postes ▾] ─ ● En direct  (NA)(PG) ── [✨ Préparer] [Publier 12] ┐
│ ⚠ 1 alerte · ⇄ 2 échanges · ✨ 1 proposition       [Copier la semaine précédente] [Historique]                          │
│ Collaborateur       Lun     Mar     Mer     Jeu     Ven     Sam    Dim   Prévu/Réalisé/Contrat                            │
│ ▾ Livraison (14)                                                                                                         │
│ Karim · Livreur     [M]     [M]     Repos   [M]⚠    [S]                  40 / 38,5 / 35  ▲                                │
│ Léa · Livreuse      [ CP ──────────── ]     [M]     [M]                  16 / 16 / 35                                     │
│ Jules · Livreur     ░M░     ░M░     ░Q░     [M]⇄                         32 / — / 35                                      │
│ … 11 autres (chargement progressif par équipe)                                                                            │
│ Couverture Tournée  2/2 ✓   3/3 ✓   1/2 ⚠   3/4 ⚠   2/2 ✓   1/1 ✓                                                        │
├──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────┤
│ Clic sur un créneau → tiroir : horaires, pause, site, poste, note, historique, [Remplacer] [Supprimer]                   │
│ Case vide → création rapide (modèle d'horaire du poste) · glisser-déposer (versionné) · Ctrl+C/V entre cases               │
└──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────┘
```

**Grands effectifs** :

- regroupement par équipe repliable ;
- chargement par équipe ou par page de 50 ;
- virtualisation des lignes ;
- recherche ;
- le repli automatique au-delà de 60 collaborateurs (ADR-736) est conservé.

**IA** : « ✨ Préparer » ouvre un tiroir avec le champ de phrase, puis le modèle compris (éditable), puis **comparaison** avant/après (cases ajoutées, déplacées, alertes), puis « Accepter en brouillon » ou « Refuser ». **Jamais de publication** depuis l'IA.

### W2 — Cockpit RH (Vue RH)

```text
┌ Vue RH · Lyon ▾ · Aujourd'hui ─────────────────────────────────────────────── ● En direct ┐
│ [42/45 présents] [3 retards] [5 demandes] [2 à signer] [Paie : 3 manquants] [Silae ⚠]       │  ← AppStatStrip (cliquables)
│ ┌ Planning · semaine 48 ✨ ─ 1 alerte ──────────┐ ┌ Activité ─────────────────────────────┐ │
│ │ mini-grille 4×7 · « Omar 48 h/40 »             │ │ 07:58 Omar · arrivée (WhatsApp)        │ │
│ │ Proposition : Sara reprend samedi [Examiner]   │ │ 07:41 Contrat d'Iván signé (mobile)    │ │
│ └────────────────────────────────────────────────┘ │ 07:30 Bulletins d'octobre · Silae 128  │ │
│ ┌ À valider (5) ─────────────────────────────────┐ └────────────────────────────────────────┘ │
│ │ Congé · Marta · 3-7 nov · laisse lun. à 2/3  [Refuser] [Valider] │                           │
│ │ Échange · Luis ⇄ Ana · jeu. soir               [Refuser] [Valider] │                         │
│ │ Correction · Karim · +20 min (motif)           [Voir]              │                         │
│ └────────────────────────────────────────────────┘                                          │
│ ┌ Présences ─────────┐ ┌ Signatures ──────┐ ┌ Paie d'octobre ───┐ ┌ Intégrations ────────┐ │
│ │ 3 retards · 1 anom.│ │ 2 contrats · 1 av.│ │ 3 variables manq. │ │ Silae ⚠ 2 rejets     │ │
│ │ [Voir l'anomalie]  │ │ [Ouvrir]          │ │ [Compléter]       │ │ [Relancer] [Détail]  │ │
│ └────────────────────┘ └───────────────────┘ └───────────────────┘ └──────────────────────┘ │
└──────────────────────────────────────────────────────────────────────────────────────────────┘
```

**Règles** :

- **Aucun compteur fictif** : une donnée absente affiche « — » ou masque le widget.
- Chaque widget est soumis à son module, à son droit et au **périmètre** du manager (`employeeScopeFor`).
- Notes de frais seulement si le module est actif ; rémunération jamais affichée sans droit.

### W3 — Fiche collaborateur

C'est le wireframe de [22](22-company-configuration-simplicity.md) §4, avec ces rubriques :

- **Vue d'ensemble** : synthèse, projections, **actions rapides** (demander un document, générer un avenant, voir le planning) ;
- **Informations personnelles** : vraies données personnelles seulement ;
- **Emploi et contrat** : poste et affectation, contrat principal, avenants, dates d'effet, historique (wireframe de [20](20-contracts-amendments.md) §4) ;
- **Temps et absences** : politique effective + origine, heures ou jours, congés, planning, anomalies ;
- **Documents** : RH, contrats et avenants signés, bulletins autorisés, preuves ;
- **Accès**.

Six rubriques au maximum, adaptées aux modules et aux droits. Aucun « Intitulé de poste » libre.

### W4 — Réglages du pointage

Wireframe en [21](21-time-attendance-policies.md) §8, avec quatre compléments :

- encart « **Contrôles légaux applicables** » : valeurs du Market en lecture seule, avec leur référence ;
- liste des **exceptions** individuelles avec filtre ;
- **canaux** et **sites** sur la même page, en sections repliables ;
- la géolocalisation affiche, pour chaque mode, ce que le salarié verra.

### W5 — Intégrations

C'est le prototype existant `/company/design-lab/integrations`, complété par l'**assistant de connexion** en 7 étapes (§5) :

```text
┌ Connecter Silae ───────────────────────────── étape 3/7 : Flux disponibles ┐
│ ① Fournisseur ✓  ② Autorisation ✓  ③ Flux  ④ Droits & sens  ⑤ Test  ⑥ Activer  ⑦ Surveiller │
│ [✓] Variables de paie   Leezr → Silae · maître : Leezr · mensuel après gel          │
│ [✓] Salariés            Silae → Leezr · lecture · rapprochement par matricule       │
│ [ ] Bulletins           non disponible pour votre contrat Silae ⓘ                    │
│                                                     [Précédent] [Continuer]         │
└──────────────────────────────────────────────────────────────────────────────────┘
```

## 8. Écrans prioritaires : wireframes Employee

### W6 — Accueil mobile

```text
┌──────────────────────────────┐
│ Bonjour Karim     ● En direct │
│ ┌ Aujourd'hui ──────────────┐ │
│ │ Tournée · 07:00–14:00     │ │
│ │ Lyon · Livraison          │ │
│ │ [   ⏵  Arrivée   ]        │ │  ← grand bouton (mode A) ; « Confirmer ma journée » (mode B) ; absent (mode C)
│ └───────────────────────────┘ │
│ À faire                       │
│ ✍ Avenant à signer      ›     │
│ 📄 Bulletin d'octobre   ›     │
│ ⏳ Congé 3-7 nov · en attente │
│ Congés : 14 j disponibles     │
├──────────────────────────────┤
│ Accueil Planning Pointage Demandes Docs │
└──────────────────────────────┘
```

### W7 — Pointage et planning

```text
┌ Pointage ─────────────────────┐   ┌ Mon planning · sem. 48 ───────┐
│ Arrivée 06:58 ✓ (position ✓)  │   │ Lun 24  M 07:00–14:00          │
│ [ Pause ]   [ Départ ]        │   │ Mar 25  M 07:00–14:00          │
│ Aujourd'hui 4 h 12 · prévu 7 h│   │ Mer 26  Repos                  │
│ Semaine 28 h / 35 h           │   │ Jeu 27  M 07:00–14:00  [Céder/Échanger] │
│ Écart : +5 min jeudi [Corriger]│  │ Ven 28  S 14:00–22:00          │
└───────────────────────────────┘   └────────────────────────────────┘
```

**États de la géolocalisation** :

- « Position non obtenue — pointage enregistré à vérifier » (jamais présenté comme une preuve de présence) ;
- « Précision faible » ;
- « Hors zone, signalé à votre responsable ».

### W8 — Demandes et documents

```text
┌ Demandes ────────────────────────┐   ┌ Documents ───────────────────────┐
│ [+ Congé] [+ Échange] [+ Note de frais*] │ À signer (1)                    │
│ En cours                          │   │  ✍ Avenant · durée du travail ›   │
│  Congé 3-7 nov · Nadia · 2 j      │   │ Bulletins                        │
│  Échange jeu. · Ana a accepté     │   │  Octobre 2026 · nouveau ›         │
│ Terminées ›                       │   │ Contrat & avenants ›              │
└───────────────────────────────────┘   │ Autres documents ›                │
 * si le module est actif                └───────────────────────────────────┘
```

## 9. Responsive, accessibilité, langue

| Sujet | Règle |
|---|---|
| Points de rupture | Ordinateur ≥ 1280, tablette 768-1279, mobile < 768. Aucun débordement horizontal de page ; seule la grille de planning défile dans sa carte, avec la colonne des noms figée. |
| Tactile | Cibles ≥ 48 px sur mobile ; appui long à la place du glisser-déposer sur tablette ; pas de glisser-déposer sur mobile |
| Clavier | Grille de planning navigable aux flèches ; Entrée ouvre le tiroir ; Échap ferme ; ordre de tabulation logique ; focus visible |
| Lecteurs d'écran | Chaque créneau a un libellé complet (« Karim, lundi 24, Tournée 07:00 à 14:00, publié ») ; changements distants annoncés via `aria-live="polite"` (sans saturer) ; boutons nommés (0 bouton sans nom, ADR-861) |
| Contraste | AA en clair et sombre (ADR-743) ; la couleur n'est jamais la seule information (code court + icône) |
| Langue | Clés i18n fr et en pour chaque libellé ; dates et nombres localisés (`displayLocale`) ; vocabulaire unique (« Préparation de la paie », jamais « Paie » seul) |

## 10. Critères d'acceptation UX (par écran livré)

| Domaine | Critère vérifiable |
|---|---|
| Utilisabilité | Parcours du §5 dans le nombre de gestes indiqué (test chronométré par un utilisateur non RH) ; 0 double saisie (test d'invariant « un éditeur ») ; message d'erreur avec la cause et l'action ; aide contextuelle sur chaque réglage avancé |
| Collaboration | Preuve à deux navigateurs et deux comptes ([04](04-collaboration-realtime.md) §10) : présence, propagation, conflit résolu, reconnexion, 0 perte, 0 fuite inter-tenant |
| Design | Bureau, tablette, mobile × clair et sombre ; captures et contrôle de débordement ; traductions fr et en complètes ; 0 bouton sans nom |
| Accessibilité | Navigation clavier de bout en bout ; audit axe sans violation critique (ADR-736) |
| Performance | Planning de 300 collaborateurs : première vue < 2 s, défilement fluide (virtualisation) ; aucun rechargement global sur un événement distant ; états de chargement squelette |
| Sécurité | Droits vérifiés côté serveur **et** interface (boutons absents, pas grisés sans explication) ; modules et plans respectés ; audits des actions sensibles ; données sensibles masquées |
| Vérité | Aucune donnée fictive, aucun compteur simulé, aucun bouton sans fonction en production |

La recette ne se limite pas à des captures ni à une compilation : elle rejoue les parcours sur le clone de recette, avec de vrais comptes.
