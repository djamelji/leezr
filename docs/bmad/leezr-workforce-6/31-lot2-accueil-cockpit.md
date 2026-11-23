# Workforce 6.0 · 31 — Lot 2 : accueil Company et Vue RH (conception, réalisation, recette)

> 2026-11-23 · ADR-892 · local, non poussé, non déployé. Base : lot 1 (`ff3d1c13`), tiroirs (`4844f9ab`).

## 1. Audit ciblé (avant)

| Écran | Constat |
|---|---|
| Accueil Company (V22) | Bannière d'accueil et « À traiter » transverse (bons), actions rapides, « Moi », puis une grille de widgets où cinq widgets RH (effectifs, présents, planning de la semaine, anomalies, heures) répètent ce que montre la Vue RH ; rien ne mène clairement à la journée de l'équipe. |
| Vue RH (ADR-874, retouchée au lot 1) | Une frise des créneaux publiés seulement (les personnes absentes, au travail sans créneau ou en anomalie n'y figuraient pas), quatre cartes « Au travail / En retard / Absents / Anomalies » en grande partie vides, une boîte « À traiter » limitée à 6 éléments, des pastilles d'information en bas de page ; pas de filtre équipe / site, pas d'échéances ; l'assistant IA affiché « Non configuré ». |
| Données | `GET /workforce/cockpit` (vraies données, périmètre du lecteur) et `GET /workforce/requests` (même boîte que « Demandes & validations »). **Défaut trouvé** : retards et états calculés en heure UTC du serveur alors que les créneaux sont stockés en heure murale (`Europe/Paris`) → une heure de décalage en France (175 min de retard affichées au lieu de 235). |
| Utilité par profil | Owner / RH : toute l'entreprise, décider vite, voir ce qui coince. Manager : son équipe, sans actions qu'il ne peut pas faire. Collaborateur : son propre espace (inchangé dans ce lot). |

## 2. Conception

**Principe** : l'accueil oriente, la Vue RH fait travailler. Aucune information RH répétée entre les deux.

### Accueil Company

```
┌ Bannière (salutation, phrase de situation, 2 actions) ─────────┐ ┌ À traiter (transverse) ┐
└────────────────────────────────────────────────────────────────┘ └────────────────────────┘
[ Actions rapides ]
L'équipe aujourd'hui · ● Actualisé il y a 3 s                         [ Ouvrir la Vue RH → ]
┌ Attendus 9 · sur 52 │ Présents 2 │ En retard 4 │ Absents 1 │ Anomalies 5 ┐   ← chaque chiffre ouvre la Vue RH filtrée
└──────────────────────────────────────────────────────────────────────────┘
Moi (mon créneau, mon pointage…)
Vue d'ensemble (widgets de l'utilisateur, sans ceux que la bande remplace : effectifs, présents, anomalies)
```

### Vue RH

```
ÉQUIPE
Vue RH                                   ● Actualisé il y a 3 s  [Planifier]  [■ Demandes · 6]
lundi 23 novembre · toute l'entreprise · situation à 16:59
[Toutes les équipes ▾] [Tous les sites ▾]  (filtre actif ✕)  Effacer les filtres
┌ Attendus 9·sur 52 │ Présents 2 │ En retard 4 │ Absents 1 │ Anomalies 5 │ À traiter 6 ┐  ← filtre la journée
└────────────────────────────────────────────────────────────────────────────────────┘
┌ Planning du jour  12 personnes  Ouvrir → ┐  ┌ Centre de travail  6 en attente  Tout voir → ┐
│      5h   8h   11h   14h   17h  20h  23h │  │ [Tout 6][Pointages 5][Feuilles 1]            │
│ BD Bob   [En retard] 241 min… ▬▬▬|▬▬  ⋮  │  │ ⓘ Marc Olivier · Feuille du 26 oct… [✓][✕]   │
│ AM Alice [Présent]   depuis 16:52 ▬|▬ ⋮  │  │ ⓘ Bob Dupont · Pointage ouvert…   [Ouvrir]   │
│ …  une ligne par personne, état en clair │  │ …  8 au plus, « n autres » → Demandes        │
└──────────────────────────────────────────┘  └──────────────────────────────────────────────┘
À surveiller
┌ Échéances (contrats 30 j, essais 14 j, avenants) ┐ ┌ Documents et signatures, intégrations ┐ [Assistant IA si configuré]
```

- **Mobile / tablette** : bande en 2 puis 3 colonnes, frise masquée (l'état et les heures restent en clair sur chaque ligne), le Centre de travail passe AVANT « À surveiller » (les décisions d'abord).
- **États** : chargement (squelettes), vide (« Personne n'est planifié… », « Rien à traiter »), filtre sans résultat (« Effacer le filtre »), erreur partielle (la boîte de demandes peut échouer sans masquer le reste), mise à niveau en attente (ADR-889).
- **Fraîcheur** : l'indicateur dit la vérité — « Actualisé il y a N s » en polling (aujourd'hui sur `leezr.test`), « En direct » seulement quand Reverb sera validé ; les composants écoutent le bus d'événements par préfixes (`useLiveRefresh`), identiques en polling et en WebSocket, plus un rechargement par minute onglet visible (les retards dépendent de l'heure).
- **Composants** : `AppPageHeader`, `AppStatStrip` (sélectionnable, version tablette ajoutée), `VCard lzr-card`, `VList`, `VTimeline` non utilisé (frise maison minimale réutilisant les couleurs du thème), `AppStatusChip`, `AppEmptyState`, `AppSelect`, `VChipGroup`, `RejectReasonDialog` (lot ADR-887), `LiveIndicator`.

## 3. Réalisation

| Fichier | Rôle |
|---|---|
| `pages/company/workforce/cockpit/index.vue` (déplacé depuis `cockpit.vue`, même route) | assemblage : en-tête, filtres, bande, mise en page responsive |
| `cockpit/_DayBoard.vue` | Planning du jour : une ligne par personne, état en clair, frise, actions de ligne |
| `cockpit/_WorkCenter.vue` | Centre de travail : boîte des demandes groupée, décisions sur place, motif de refus |
| `cockpit/_Watch.vue` | À surveiller : échéances, documents et signatures, intégrations, IA si configurée |
| `modules/company/workforce/useHrCockpit.js` | données : chargement unique partagé, fusion par personne, compteurs, filtres (cookie), bus temps réel |
| `modules/company/workforce/requestItems.js` | libellés / icônes / tons des demandes, partagés avec « Demandes & validations » (deux versions divergentes supprimées) |
| `components/home/WorkforceTodayBand.vue` + `CompanyHome.vue` | bande « L'équipe aujourd'hui » ; widgets doublons masqués en consultation (disposition enregistrée intacte, recompactage d'affichage) |
| `HrCockpitReadModel.php` | heure murale du marché, filtres équipe / site dans le périmètre, `expected`, `deadlines`, `signatures` |
| `AppStatStrip.vue` | 3 colonnes au plus en tablette pour les bandes de plus de 4 cellules |

Aucune nouvelle table, aucune migration, aucun nouveau composant statistique.

## 4. Recette

**Vrai `leezr.test` (Owner)** : accueil et Vue RH, bureau / tablette / mobile, clair / sombre, 0 erreur console ou réseau, 0 débordement. (Aucun créneau publié aujourd'hui sur `leezr` : la journée y montre les anomalies réelles.)

**Clone `leezr_recipe_lot0`** (journée réaliste créée par les vrais services, notes « Recette ADR-892 » : créneaux publiés, arrivées, retards, absence approuvée) :

| Contrôle | Résultat |
|---|---|
| Accueil → bande | 9 attendus sur 52, 2 présents, 4 en retard, 1 absent, 5 anomalies (mêmes chiffres que la Vue RH) |
| Clic « En retard » sur l'accueil | Vue RH `?focus=late`, 4 lignes, cellule active (`aria-pressed`) |
| Planning du jour | 12 personnes : retards (avec minutes et heure prévue, en heure murale), anomalies (+ « 1 autre » quand plusieurs), présents, à venir, terminé, absent |
| Filtre équipe | appliqué côté serveur ; une équipe sans personne planifiée → état vide avec « Effacer le filtre » |
| Centre de travail | congé validé (200), feuille de temps refusée avec motif (200) ; « À traiter » 8 → 6 = « Tout · 6 » de Demandes & validations |
| Autre société | `GET /workforce/cockpit` avec la société 2 → 403 |
| Manager à droits réduits (rôle de recette `workforce.view` seul, sur le clone) | « votre équipe », 3 personnes (lui et ses deux rattachés), pas de bouton « Planifier », pas d'intégrations ; 1 seul appel par API à l'ouverture |
| Compte sans `workforce.view` (Alice) | renvoyé vers la page 403, aucune donnée |
| Console / réseau | 0 erreur (hors 403 volontaire du test multi-société) |

Captures : `captures/lot2/before` (accueil, Vue RH avant) et `captures/lot2/after` (`leezr.test` et clone, 6 combinaisons appareil × thème).

## 5. Limites et risques restants

1. La Vue RH montre le jour courant ; pas de navigation vers un autre jour (le planning le fait).
2. Le filtre « site » retient les personnes planifiées sur ce site aujourd'hui (une présence sans créneau n'a pas de site).
3. La ligne « maintenant » de la frise suit l'horloge du navigateur ; décalage possible si le navigateur n'est pas dans le fuseau de la société.
4. Les autres widgets RH de l'accueil (planning de la semaine, heures) restent : ils portent une information différente (semaine, tendance).
5. Les retards d'avant ce lot étaient faux d'une heure en France (corrigé) : les écrans qui réutiliseraient ailleurs la même logique UTC sont à vérifier au lot 3 (planning, pointage).
