# Workforce 6.0 · 21 — Politiques de suivi du temps : Company, rôle, collaborateur

> Consolidation du 2026-11-23. **Décision produit du propriétaire** : chaque Company choisit comment ses collaborateurs suivent leur temps, avec trois niveaux de réglage. Ce document la traduit sans créer de second moteur.
>
> - Le pointage reste `ClockInUseCase`.
> - Les règles de temps restent `ShiftRuleValidator` et le résolveur de règles de `WorkingTimeSetupService`.
> - Les obligations légales restent portées par `MarketRuleSet`.

## 1. Ce qui existe

| Élément | Preuve | Usage ici |
|---|---|---|
| Pointage unique | `ClockInUseCase` ; `TimeEntry.source` ∈ manual, mobile, kiosk, import | Le mode A l'utilise tel quel ; les canaux s'ajoutent en F4 |
| Régime contractuel | `EmploymentContract.work_model_key` ∈ horaire, forfait_jours, forfait_heures | Contrôle de compatibilité du mode |
| Règles de temps résolues par source | `WorkingTimeSetupService` : chaque règle porte `source` (default, company), `mutability` et le **minimum légal** (`legal`) | Même mécanisme d'héritage, étendu d'un niveau |
| Sites | `WorkLocation` (nom, adresse, fuseau) | Zones de pointage et géolocalisation |
| Poste | `JobRole` (un poste par salarié : `workforce_employees.job_role_id`) | Niveau « rôle » (§3) |
| Rôle d'accès | `CompanyRole` (un rôle par membre : `memberships.company_role_id`) | **Pas** porteur de la politique (§3) |
| Mode de suivi, journalier, sans pointage, géolocalisation | — | **À créer** |

## 2. Trois modes

| Mode | Pour le salarié | Pour le manager | Comptage |
|---|---|---|---|
| **A — Pointage horaire** | Arrivée, début et fin de pause, départ ; ses heures ; écarts au planning ; demande de correction | Présences en direct, anomalies, validation des corrections, dans son périmètre | Heures réelles (moteur existant) |
| **B — Suivi journalier** | Confirmer « journée travaillée », demi-journée si la politique l'autorise, repos, absence ; demander une correction | Jours déclarés, alertes (jours non confirmés, repos insuffisants) | **Jours** (forfait jours valide) ou journées déclarées |
| **C — Sans pointage individuel** | **Aucun bouton de pointage** ; planning, absences et contrat restent visibles | Planning publié et absences ; écarts déclarés par exception | Le **mécanisme de substitution** déclaré (§5) |

**Règles de prudence** :

- **Un cadre n'est pas automatiquement au forfait jours.** Le mode B n'est proposé par défaut que si le contrat applicable est `forfait_jours`, ce qui suppose un accord collectif et une convention individuelle. Sinon, B reste possible comme *modalité de déclaration*, mais le comptage reste en heures selon le régime.
- **« Sans bouton » n'est pas « sans obligation ».** Le mode C n'est activable que si la règle du Market le permet pour le régime concerné et qu'un mécanisme de substitution est désigné (§5). Exemple français à faire valider par le juriste : le décompte individuel du temps est exigé lorsque les salariés ne suivent pas un horaire collectif affiché (Code du travail, art. D. 3171-8). Ces règles sont des **données de Market**, jamais un `if('FR')`.

## 3. Niveau « rôle » : le poste, pas le rôle d'accès (décision D-13)

Les exemples du propriétaire (Chauffeur, Responsable d'exploitation, Employé administratif, Direction) sont des **postes métier**. ADR-817 a déjà décidé que **« le poste porte les exigences, le rôle porte les accès »**.

Accrocher la politique de pointage au `CompanyRole` (RBAC) transformerait le RBAC en moteur de règles métier, ce que le propriétaire exclut. Ce serait aussi contradictoire avec ADR-817.

**Proposition** : la politique de référence est portée par le **poste** (`JobRole`). Elle se règle dans l'écran Postes & organisation, présenté à l'utilisateur comme « rôle métier ».

- **Avantage** : un salarié n'a **qu'un poste** à une date donnée. La règle est déterministe et le cas « plusieurs rôles » ne peut pas se produire pour le suivi du temps.
- **Si le propriétaire préfère le rôle d'accès** :
  - un rôle porterait seulement une **politique de référence** facultative, jamais une permission ;
  - pour une personne qui aurait plusieurs rôles applicables (cas futur multi-sites ou multi-rôles), on désigne explicitement **le rôle applicable au suivi du temps** sur la fiche ;
  - sans désignation et avec des politiques incompatibles, Leezr signale le conflit et applique la politique Company jusqu'à la résolution par une personne autorisée.

**Arbitrage demandé** : D-13 ([14](14-roadmap.md) §4).

## 4. Héritage et résolution

```mermaid
flowchart TB
  M["Défaut du Market + JobDomain<br/>(proposé à l'activation de Workforce)"] --> C["Politique Company<br/>Réglages RH › Suivi du temps"]
  C --> P["Politique du poste<br/>(référence, facultative)"]
  P --> E["Exception du collaborateur<br/>(datée, motif)"]
  E --> R{"Résolution à la date"}
  R --> K{"Compatible avec le contrat applicable<br/>et les règles du Market ?"}
  K -- oui --> OK["Politique effective<br/>+ origine affichée"]
  K -- non --> X["« Politique à revoir »<br/>application du défaut conforme le plus proche<br/>+ tâche pour une personne autorisée"]
```

### Matrice des règles d'héritage

| Élément de politique | Company | Poste | Collaborateur | Plancher non dérogeable |
|---|---|---|---|---|
| Mode (A, B, C) | Défaut | Peut remplacer | Peut remplacer (exception datée) | Compatibilité contrat + Market |
| Pauses (durée minimale, déclenchement) | Défaut | Peut durcir | Ne peut **pas** assouplir | Minimum légal (`legal` du résolveur) |
| Validation (auto, manager, RH) | Défaut | Peut remplacer | — | — |
| Canaux autorisés (web, app, borne, QR, WhatsApp, Telegram) | Liste | Sous-ensemble | Sous-ensemble | Canaux activés par module et par Market |
| Géolocalisation | Désactivée, conditionnelle ou requise (§7) | Peut restreindre | Peut restreindre ; « requise » seulement avec justification | Règles de protection des données du Market |
| Sites ou zones | Liste | Sous-ensemble | Sous-ensemble | — |
| Corrections (délai, justificatif) | Défaut | Peut durcir | — | — |
| Notifications (rappels, oublis) | Défaut | Peut remplacer | Préférence personnelle pour les canaux | — |
| Périmètre des responsables | Hérite du RBAC et de `employeeScopeFor` | — | — | Le RBAC reste seul juge de l'accès |

**Résolution** : la valeur la plus spécifique l'emporte (collaborateur > poste > Company > défaut Market), **sauf** pour les éléments marqués « ne peut pas assouplir », où la règle la plus protectrice s'applique.

Chaque niveau est **daté** (`effective_from`) : on sait quelle politique s'appliquait à une date donnée, et les pointages historiques ne sont jamais réinterprétés.

### Objets proposés (aucune migration exécutée)

| Objet | Contenu |
|---|---|
| `time_tracking_policies` | Politiques nommées par Company (mode, pauses, validation, canaux, géolocalisation, sites, corrections, notifications) ; la politique Company est l'une d'elles, marquée par défaut |
| `time_policy_assignments` | `scope` (company, job_role, employee), `scope_id`, `policy_id`, `effective_from`, `effective_to`, `reason`, `created_by` |
| `TimePolicyResolver::at(employee, date)` | Seul lecteur : renvoie la politique effective, son **origine** et les éventuels conflits ; utilisé par le portail, le pointage, le cockpit et la pré-paie |

## 5. Mode C : le mécanisme de substitution

L'activation du mode C exige de choisir un mécanisme parmi ceux que le Market accepte :

- horaire collectif affiché + planning publié ;
- déclaration hebdomadaire validée ;
- autre mécanisme listé par la règle du Market.

Sans mécanisme valide, Leezr refuse le mode C pour ce régime, avec un message clair.

## 6. Changement de poste, de rôle ou de contrat

**Exemple : Karim passe de Livreur à Responsable d'exploitation au 01/10/2026.**

| Étape | Ce qui se passe |
|---|---|
| 1 | La RH change le poste avec une date d'effet. C'est une action dédiée, jamais une fusion silencieuse ([19](19-employee-single-source-of-truth.md) §5) ; si le contrat le fige, elle passe par un avenant ([20](20-contracts-amendments.md)). |
| 2 | Le résolveur recalcule **pour le 01/10** : poste Livreur = mode A, poste Responsable d'exploitation = mode B. |
| 3 | **Exception individuelle préservée** : si Karim avait une exception (par exemple « borne interdite »), elle est conservée et réévaluée ; si elle devient incompatible, la fiche l'indique. |
| 4 | **Compatibilité contractuelle** : son contrat est `horaire`. Le mode B « journalier » est accepté comme modalité de déclaration, mais le comptage reste en heures, avec un avertissement « régime horaire : le comptage reste en heures ». S'il fallait un forfait jours, il faudrait un avenant. |
| 5 | Jusqu'au 30/09, Karim pointe en mode A ; dès le 01/10, son portail affiche « Confirmer ma journée ». **Aucun pointage antérieur n'est modifié.** |
| 6 | Événement `time.policy_changed` : son portail, le cockpit de son manager et la fiche sont actualisés en direct. |

**Avenant modifiant le régime** : le même mécanisme s'applique à la date d'effet de l'avenant ([20](20-contracts-amendments.md) §3).

## 7. Géolocalisation proportionnée

| Comportement | Signification |
|---|---|
| **Désactivée** (défaut proposé) | Aucune position n'est demandée |
| **Conditionnelle** | Position demandée seulement dans des cas définis : pointage hors d'un site connu, pointage mobile pour une intervention extérieure. Le refus est accepté, et le pointage est marqué « sans position » pour vérification. |
| **Requise** | Le pointage mobile exige une position, **seulement** quand c'est justifié (aucun autre moyen raisonnable de contrôler le lieu de travail, par exemple une intervention sur un site client). Justification écrite par la Company, affichée au salarié. |

**Règles transversales** :

- position **ponctuelle**, au moment du pointage seulement ;
- jamais de trajet ni de suivi continu ;
- aucune position hors des pointages ;
- précision arrondie à l'usage (contrôle de zone) ;
- accès limité aux personnes autorisées (droit dédié, journal des consultations) ;
- conservation courte, paramétrée par le Market ;
- information du salarié dans son portail.

La doctrine française de la CNIL encadre strictement la géolocalisation des salariés pour le contrôle du temps ; les valeurs exactes sont **à faire valider** (D-11).

**Cas limites** :

| Situation | Comportement |
|---|---|
| GPS refusé | Mode conditionnel : pointage accepté « sans position ». Mode requis : refus avec l'alternative prévue (borne, QR du site, ou demande de correction). |
| Signal insuffisant (précision > seuil) | Pointage accepté avec « précision faible » ; aucune décision automatique défavorable |
| Pas de réseau | L'app enregistre l'heure locale et la position ponctuelle, puis envoie au retour du réseau. Le serveur garde **son** horodatage de réception à côté de celui de l'appareil ; un écart supérieur au seuil devient une anomalie à vérifier. |
| Hors zone | Pointage accepté et signalé « hors zone » au manager, sans blocage par défaut. Le blocage n'est possible qu'en mode requis, avec la justification. |
| Modification de la politique | Historisée (qui, quand, ancienne et nouvelle valeur) et annoncée aux salariés concernés |

### Scénario : pointage géolocalisé

1. Léa, chauffeuse, a la politique « Chauffeur » : mode A, géolocalisation **conditionnelle** (requise seulement hors des sites connus).
2. À 06:58, depuis l'app, elle appuie sur « Arrivée ». Elle est sur un site client (Carrefour Vénissieux), hors des sites de l'entreprise, donc l'app demande la position **une fois**.
3. Elle accepte ; la précision est de 25 m. Le serveur vérifie la zone de la mission du jour (le site client figure dans son planning), avec une tolérance de 200 m : c'est conforme.
4. `ClockInUseCase(source=mobile, geo={lat, lng, precision}, at=06:58)` crée le pointage. Événement `time.clocked_in` : présence en direct chez son manager, écart au planning calculé (prévu 07:00).
5. Le manager voit « Léa · App · 06:58 · position vérifiée ». Il voit les **coordonnées** seulement s'il a le droit dédié, et la consultation est journalisée.
6. Si Léa avait refusé la position, le pointage aurait été enregistré « sans position — à vérifier ». Le manager valide ou demande une précision ; rien n'est bloqué.
7. La position est supprimée automatiquement au terme de la durée de conservation du Market. Le pointage reste.

## 8. Wireframe : réglages à trois niveaux

```text
RÉGLAGES RH › SUIVI DU TEMPS (Company)                                  [Simple | Avancé]
┌───────────────────────────────────────────────────────────────────────────────────────┐
│ Comment vos collaborateurs suivent-ils leur temps par défaut ?                          │
│ (•) Pointage horaire   ( ) Suivi journalier   ( ) Sans pointage individuel ⓘ            │
│ Pauses : 20 min dès 6 h (minimum légal) ✔   Validation : par le responsable ▾          │
│ Canaux : [✓] App  [✓] Web  [ ] Borne  [ ] QR du site  [ ] WhatsApp (module)             │
│ Géolocalisation : (•) Désactivée  ( ) Conditionnelle  ( ) Requise (justification)       │
│ ─ Exceptions par poste ─────────────────────────────────────────────────────────────── │
│  Chauffeur-livreur        Pointage horaire · géoloc. conditionnelle · App      [Modifier]│
│  Responsable d'exploitation  Suivi journalier                                    [Modifier]│
│  12 postes utilisent la politique Company                                               │
└───────────────────────────────────────────────────────────────────────────────────────┘

POSTES & ORGANISATION › Chauffeur-livreur › Suivi du temps
┌───────────────────────────────────────────────────────────────────────────────────────┐
│ ( ) Hériter de la Company (Pointage horaire)   (•) Politique propre au poste              │
│ Mode : Pointage horaire · Géolocalisation : conditionnelle (sites clients) · Canaux : App │
│ S'applique à 14 collaborateurs · 1 exception individuelle                                 │
└───────────────────────────────────────────────────────────────────────────────────────┘

FICHE › Karim Mansour › Temps › Suivi du temps
┌───────────────────────────────────────────────────────────────────────────────────────┐
│ Politique effective : Pointage horaire — héritée du poste Chauffeur-livreur ✔            │
│ ( ) Hériter (recommandé)   (•) Personnaliser à partir du [01/12/2026]  motif : ________ │
│   Canaux : App, Borne (Usine Lille) · Géolocalisation : désactivée                        │
│ [Rétablir la politique héritée]                                                           │
│ Historique : 01/12 personnalisée par Emma (borne de Lille) · 01/01 héritée du poste       │
└───────────────────────────────────────────────────────────────────────────────────────┘
```

## 9. Tests d'acceptation

- La résolution respecte l'ordre collaborateur > poste > Company > Market, et le plancher protecteur s'applique aux pauses.
- Une exception individuelle ne modifie aucun autre salarié du même poste.
- « Rétablir la politique héritée » supprime l'exception à la date choisie, sans toucher l'historique.
- Mode C refusé sans mécanisme de substitution valide pour le Market.
- Changement de poste daté : les pointages antérieurs sont inchangés, la nouvelle politique s'applique à la date.
- Un avenant vers le forfait jours rend « horaire » incompatible : la tâche « à revoir » apparaît.
- Aucune position n'est enregistrée hors d'un pointage ; la position est purgée à l'échéance ; chaque consultation est journalisée.
- Mode C : aucun bouton de pointage dans le portail du salarié, et l'API de pointage le refuse.
