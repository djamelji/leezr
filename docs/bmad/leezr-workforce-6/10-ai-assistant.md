# Workforce 6.0 · 10 — Agent IA RH opérationnel

> **Révision du 2026-11-23** : l'IA n'est plus une simple source de suggestions. C'est un **agent opérationnel** à trois niveaux, qui agit **uniquement par les outils métier de Leezr**, avec les droits réels de l'utilisateur.

## 1. Socle existant (réutilisé tel quel)

`app/Core/AI` fournit :

- la passerelle (`AiGatewayManager`) ;
- les adaptateurs Anthropic, Ollama (local) et Null ;
- les politiques par Company (`AiPolicy`, `AiPolicyResolver`) ;
- les quotas (`AiQuotaManager`) et le journal (`AiRequestLog`) ;
- le registre des contrats de module (`AiModuleContractRegistry`) ;
- la gouvernance Platform.

Ce document ajoute l'**exécution d'outils**, les **propositions** et les **ordres permanents**, sans créer un deuxième moteur.

## 2. Trois niveaux

| Niveau | Ce que fait l'agent | Exemples | Ce qui est écrit | Validation |
|---|---|---|---|---|
| **1 — Assistance** | Répond, explique, résume, recherche, analyse | « Pourquoi Karim est-il en dépassement ? » · « Résume la semaine RH » · « Quels pointages sont anormaux ? » · « Que dit notre règle sur le repos ? » | Rien | — |
| **2 — Préparation d'actions** | Prépare un **objet brouillon** typé, que l'humain ouvre, corrige et applique | Planning généré à partir d'une phrase · remplaçant proposé · import Excel préparé (mapping + simulation) · intégration ou départ préparés (liste d'étapes) · brouillon de workflow · brouillon de communication · mapping de connecteur | Un **brouillon** seulement (shifts `draft`, plan d'import, workflow inactif, message non envoyé) | Clic humain obligatoire pour appliquer, avec un aperçu |
| **3 — Automatisations encadrées** | Exécute des **tâches répétitives préautorisées** par un administrateur | Relances (document manquant, demande sans réponse) · rappels de pointage · synchronisations planifiées · création de brouillons récurrents (planning type de la semaine suivante) · rapprochement de pointages évidents | Des actions **déterministes et non sensibles**, dans les limites de l'ordre permanent | Autorisation préalable de l'ordre permanent ; journal ; arrêt immédiat |

### Actions toujours exclues du niveau 3 (validation humaine obligatoire)

- Publier un planning.
- Valider ou refuser un congé, une note de frais, une feuille de temps.
- Toute modification de droits, de rôle ou d'accès.
- Embauche, sortie, contrat, avenant.
- Envoi de paie ou de variables.
- Communication probante.
- Toute écriture **à impact financier**.
- Toute décision dont la **conformité légale** dépend d'une appréciation.

Ces règles sont codées dans le registre des outils (§3), pas seulement dans le prompt.

## 3. Comment l'agent agit : outils métier, jamais la base

```mermaid
flowchart LR
  U["Utilisateur (droits réels,<br/>Company, périmètre)"] --> AG["Agent<br/>(passerelle IA existante)"]
  AG -- "appel d'outil typé" --> TR["Registre des outils IA<br/>(déclaré par chaque module)"]
  TR --> CHK{"Contrôles<br/>· droit de l'utilisateur<br/>· niveau autorisé<br/>· données minimisées"}
  CHK -- lecture --> RM["Read-models existants"]
  CHK -- préparation --> DR["Brouillons<br/>(objets typés)"]
  CHK -- exécution niv. 3 --> UC["Cas d'usage<br/>(mêmes règles que l'UI)"]
  RM --> AG
  DR --> UI["Interface : aperçu → validation humaine"]
  UC --> BUS["Bus d'événements (origin=ai:…)"]
```

- Chaque module **déclare ses outils** comme il déclare ses permissions :

  ```text
  planning.parse_need(text)                    → StaffingModel
  planning.generate_draft(model, week)         → DraftShiftSet
  planning.propose_fixes(violations)           → FixOption[]
  time.anomalies(period)                       → Anomaly[]
  leave.balance(employee)                      → Balance
  import.prepare(file)                         → ImportPlan
  workflow.draft(description)                  → WorkflowDraft
  comms.draft(audience, intent)                → MessageDraft
  integration.suggest_mapping(sample)          → MappingDraft
  ```

  Chaque outil porte : `level` (1, 2 ou 3), `permission` requise, `sensitivity` des sorties et `schema` d'entrée et de sortie.
- L'agent **n'a pas d'accès SQL** ni de route privée. Un outil appelle un read-model ou un cas d'usage **en tant que l'utilisateur** : un manager ne voit jamais au-delà de son périmètre.
- **Le contrôle légal reste déterministe.** Les sorties de planning passent toujours par `ShiftRuleValidator`, et seules les options conformes sont présentées comme « conformes ».
- **Traçabilité** : chaque brouillon ou action porte `origin=ai:{request_id}`, relié à `AiRequestLog`.

## 4. Parcours de référence

| Parcours | Niveau | Détail |
|---|---|---|
| Planning à partir d'une phrase | 2 | [17](17-live-scenarios.md) §4 : phrase → modèle éditable → génération déterministe → validateur → corrections revalidées → publication humaine |
| Dépassement détecté (référence : « Omar 48 h sur 40 ») | 1 → 2 | L'agent détecte, propose « Sara assure le samedi », revalide ; le manager **valide la proposition** |
| Remplacement d'un absent | 2 | Candidats éligibles classés ; le manager propose, le salarié accepte |
| Import Excel | 2 | Colonnes reconnues, mapping proposé, **simulation** (créations, mises à jour, doublons), confirmation humaine ; même moteur que le connecteur universel |
| Intégration et départ | 2 | Liste d'étapes préparée à partir des exigences du poste (ADR-817) et des documents requis ; la RH lance |
| Demandes salarié | 1 | « Combien de congés me reste-t-il ? » · « Comment échanger mon jeudi ? », avec un lien vers l'assistant guidé |
| Explication des règles | 1 | Cite la règle Leezr configurée ; mention « explication, pas avis juridique » |
| Accompagnement manager | 1 | Résumé de la journée, demandes en attente, alertes |
| Pointage par messagerie | 1 (interprétation) | L'agent interprète un message ambigu, puis **l'outil de pointage** enregistre ([17](17-live-scenarios.md) §3) |
| Relances | 3 | Ordre permanent « relancer chaque lundi les documents manquants », avec plafond d'envois |

## 5. Garde-fous

1. **Droits** : ceux de l'utilisateur. L'agent d'un ordre permanent agit au nom d'un **compte de service limité** créé par l'administrateur ; ses scopes sont affichés et il est révocable.
2. **Minimisation** :
   - pseudonymisation dès que possible ;
   - jamais de NIR, d'IBAN, de motif médical ni de document personnel envoyé au fournisseur d'IA ;
   - seuls les **résultats d'outils nécessaires** quittent Leezr.
3. **Cadre** :
   - l'IA est désactivée par défaut ;
   - l'administrateur Company l'active en connaissant le fournisseur, la région et la conservation ;
   - Platform autorise les fournisseurs par marché ;
   - option IA locale (Ollama).
4. **Coûts** :
   - quotas par Company ;
   - consommation visible ;
   - dégradation propre au-delà du quota ;
   - un ordre permanent ne peut pas consommer au-delà de son plafond.
5. **Arrêt** : « Suspendre l'IA » coupe immédiatement tous les ordres permanents de la Company.

## 6. Assistant externe connecté (ChatGPT, Claude, Gemini, Mistral) — serveur MCP Leezr

**Pourquoi.** La référence annonce « votre assistant IA connecté à vos données RH ». Le protocole MCP (*Model Context Protocol*) est un standard ouvert qui permet à un assistant d'appeler des outils exposés par un service, avec une autorisation OAuth.

**Proposition.** Un **serveur MCP Leezr** qui expose **un sous-ensemble** du registre d'outils (§3), avec quatre règles :

- **Authentification** : OAuth 2.1 (*authorization code* + PKCE), avec le même serveur d'autorisation que l'API v1 ([06](06-public-api.md)) et un consentement par Company. L'utilisateur se connecte et voit les outils demandés.
- **Droits** : l'intersection des droits de l'utilisateur et des scopes accordés au client MCP. **Jamais** administrateur complet, **jamais** de données sensibles par défaut.
- **Écriture** : uniquement des outils de **niveau 2**, qui créent des brouillons dans Leezr. L'application se fait dans Leezr, par un humain (« Votre assistant a préparé un planning : ouvrir »).
- **Journal** : chaque appel est tracé (client, outil, utilisateur), révocable depuis « Intégrations › Assistants connectés ».

**Risque à intégrer** : un assistant externe peut être manipulé par un contenu qu'il lit (injection de prompt). Les outils exposés sont donc :

- en lecture limitée ;
- en écriture sous forme de brouillon seulement ;
- plafonnés en volume.

Aucune action irréversible n'est exposée.

## 7. Tests d'acceptation

- Un manager n'obtient jamais de résultat d'outil hors de son périmètre (test sur chaque outil).
- 100 % des propositions de planning affichées comme « conformes » passent `ShiftRuleValidator`.
- Aucune charge utile envoyée au fournisseur ne contient de NIR, d'IBAN ni de motif médical (IA simulée).
- Un outil de niveau 3 hors d'un ordre permanent est refusé ; un outil d'action sensible n'existe pas au niveau 3.
- Client MCP révoqué : 401 en moins de 60 s ; un outil d'écriture MCP ne produit qu'un brouillon.
