# Workforce 6.0 · 02 — Vision produit

## 1. La réponse en une phrase

> **Révision du 2026-11-23.** Workforce est un **espace RH vivant** :
> - des salariés agissent depuis plusieurs appareils (app, web, borne, QR, WhatsApp, Telegram) ;
> - les managers collaborent sur les mêmes écrans sans s'écraser ;
> - l'IA prépare et assiste ;
> - les modules communiquent par un bus d'événements unique ;
> - les systèmes externes participent au même flux ;
> - toute personne autorisée voit chaque changement **sans rechargement**.
>
> Ce n'est ni seulement une plateforme d'API, ni seulement un planning esthétique. La référence analysée est en [16](16-reference-tramitapp.md), et les parcours en [17](17-live-scenarios.md).

Leezr devient une **plateforme RH collaborative, temps réel et ouverte**. Les trois piliers ci-dessous reposent sur un **socle vivant commun** ([04](04-collaboration-realtime.md)) :

- outbox ;
- bus d'événements ;
- temps réel honnête ;
- versions et conflits ;
- projections.

Le planning, le pointage, les congés, les documents, la paie, les notifications, l'IA et les connecteurs l'utilisent tous. Aucun n'a son propre mécanisme d'actualisation.

- **Un socle Workforce unique et collaboratif.** Personnes, contrats, planning, pointage multicanal, temps, congés et dossier vivant, avec des versions, des conflits expliqués et une diffusion en direct.
- **Une infrastructure d'intégration universelle**, horizontale et propre au Core :
  - une API Leezr versionnée ;
  - des identités machine ;
  - des webhooks signés ;
  - un registre des identifiants externes ;
  - un moteur de synchronisation avec un système maître par donnée, la détection des conflits et une supervision.
- **Des connecteurs, qui sont des modules comme les autres.** Un connecteur générique, par fichier, SFTP ou API REST, et des modules partenaires (ADP, Silae, Lucca…) qui ne font que **déclarer** des capacités sur cette infrastructure, sans jamais la recréer.

L'IA et les automatisations s'appuient sur ces trois piliers. Elles proposent, elles n'imposent pas : le contrôle légal reste déterministe et toute décision RH sensible exige une validation humaine.

```mermaid
flowchart TB
  subgraph Company["Company (un seul JobDomain)"]
    UI["Personnes · Planning · Temps · Congés · Cockpit RH · Intégrations"]
  end
  subgraph Workforce["Socle Workforce (modules existants)"]
    WF["Employees · Contrats · Shifts · Temps · Congés · Documents · Signature"]
    COL["Socle collaboratif<br/>versions · 409 · temps réel"]
  end
  subgraph Core["Infrastructure horizontale (Core, sans métier)"]
    API["API Leezr v1<br/>identités machine · scopes"]
    INT["Moteur d'intégration<br/>connexions · mapping · synchronisations<br/>identifiants externes · conflits"]
    HOOK["Événements métier<br/>webhooks signés · outbox"]
    AUTO["Automatisations"]
    AI["Passerelle IA gouvernée"]
    NOTIF["Notifications<br/>in-app · e-mail · SMS · probant"]
  end
  subgraph Connecteurs["Modules connecteurs"]
    GEN["Connecteur universel<br/>CSV · SFTP · REST · webhooks"]
    P1["ADP"]
    P2["Silae"]
    P3["Lucca"]
    P4["Prestataire de paie générique"]
  end
  EXT[("Systèmes des Companies<br/>et prestataires")]
  UI --> WF
  WF --- COL
  WF --> HOOK
  HOOK --> AUTO
  HOOK --> INT
  API <--> EXT
  INT --> GEN
  INT --> P1
  INT --> P2
  INT --> P3
  INT --> P4
  GEN <--> EXT
  P1 <--> EXT
  P2 <--> EXT
  P3 <--> EXT
  P4 <--> EXT
  AI -.propose.-> UI
  NOTIF --> UI
```

## 2. Cohérence avec la doctrine en vigueur — arbitrage préalable (D-1)

| Règle | Ce que dit la doctrine | Position de Workforce 6.0 |
|---|---|---|
| ADR-561 | Leezr n'est **pas** un logiciel RH ; Workforce est **en stabilisation**, son extension est reportée jusqu'au socle horizontal et au 2ᵉ vertical | **Tension directe.** Je propose de scinder (D-1) : |
| ADR-562 | Aucun métier dans le Core | L'infrastructure d'intégration est **horizontale** : elle sert tout aussi bien Expéditions, Facturation et `contacts`. Elle va dans le Core, comme la passerelle de paiement ou la passerelle IA. Les connecteurs sont des **modules**. |
| ADR-563 | Socle horizontal à construire : `contacts`, `invoicing`, `catalog`… | L'API et le moteur d'intégration **accélèrent** ce socle : la facturation client et les contacts en bénéficient d'emblée |
| ADR-566 | Largeur avant profondeur ; pas de coquille vendable | Un module partenaire n'est publié qu'avec une **capacité réellement vérifiée** (contrat d'API signé, environnement de test). Aucune vitrine vide. |
| ADR-567 PP1-PP6 | Automatiser, ne jamais redemander, réutiliser, réduire les clics | Le principe directeur des connecteurs est de « ne jamais ressaisir dans le logiciel de paie » |

**Mise à jour du 2026-11-23.** Le propriétaire demande explicitement de prévoir, comme **extensions activables** :

- les notes de frais ;
- les communications probantes ;
- le pointage multicanal ;
- les échanges de shifts.

D-1 devient donc une **confirmation formelle** de cette évolution de la doctrine ADR-561 (stabilisation → extension contrôlée de Workforce). La proposition initiale ci-dessous est conservée pour la trace.

**Proposition D-1 (initiale)** :

- **Autorisé immédiatement**, car c'est de la stabilisation ou de l'infrastructure horizontale :
  - socle collaboratif ;
  - planning visuel, à partir des vues existantes ;
  - cockpit, à partir du moteur de widgets ;
  - API ;
  - moteur d'intégration ;
  - connecteur universel ;
  - premier connecteur de paie.
- **Soumis à un GO doctrinal explicite**, car c'est une extension RH :
  - notes de frais ;
  - échanges de shifts entre pairs ;
  - envois probants ;
  - analytique RH avancée.

## 3. Personae et promesse

| Persona | Promesse 6.0 | Mesure de valeur (PP6) |
|---|---|---|
| Gérant de PME | « Je branche mon cabinet de paie en 10 minutes et je ne ressaisis plus rien » | Nombre de saisies évitées par mois, délai de clôture de la paie |
| RH / gestionnaire | « Je vois ce qui bloque la paie avant le 25 » | Variables manquantes à J-5, anomalies résolues |
| Manager | « Je planifie avec mon équipe sans écraser le travail d'un collègue » | Conflits 409 résolus sans perte, publication en un clic |
| Collaborateur | « Je vois mon planning, je demande un congé ou un échange, je suis prévenu » | Délai de réponse aux demandes |
| Cabinet ou prestataire de paie | « Je reçois des variables propres, je dépose les bulletins, j'accuse réception » | Taux de rejet des variables |
| DSI d'une Company | « J'ai une API documentée, des jetons limités, des webhooks signés » | Délai d'intégration, nombre d'incidents |
| Opérateur Platform | « Je publie un connecteur par marché, je supervise les erreurs sans voir les données RH » | Taux de synchronisations réussies, temps moyen de résolution |

## 4. Principes de conception (non négociables)

0. **Vivant par conception.** Toute ressource éditable de plusieurs endroits déclare son contrat vivant ([04](04-collaboration-realtime.md) §4). L'indicateur « En direct » n'apparaît que lorsque la synchronisation est réellement intacte.

1. **Un seul moteur par fonction.** Planning, contrôles légaux, notifications, IA, temps réel, documents et audit : on étend l'existant. Le connecteur est un adaptateur, jamais un sous-système.
2. **Le module n'est pas la connexion.** Activer le module ADP ouvre la possibilité de connecter un compte ADP. La connexion est un objet séparé, propre à la Company, avec ses secrets, son état et ses flux.
3. **Un système maître par donnée**, déclaré et visible. Aucune écriture silencieuse : un conflit devient une tâche humaine.
4. **Contrats métier, jamais de tables.** L'API comme les connecteurs écrivent à travers les cas d'usage existants (`CreateEmployeeData`, `ApproveLeaveData`…). Les règles, les droits et l'audit s'appliquent donc à l'identique.
5. **Données sensibles fermées par défaut** : santé, NIR, IBAN, documents personnels, rémunération. Chaque scope sensible s'ouvre explicitement, se journalise et se justifie.
6. **La simplicité d'abord.** Le mode standard montre qui est connecté, ce qui est partagé, dans quel sens, la dernière synchronisation et le bouton « Tout arrêter ». Le détail technique est en mode avancé.
7. **Honnêteté des capacités.** L'écran n'affiche que les flux réellement disponibles pour le contrat du fournisseur. Rien n'est supposé bidirectionnel.

## 5. Ce que 6.0 n'est pas

- Ce n'est pas un logiciel de paie : le calcul des cotisations reste chez le prestataire certifié.
- Ce n'est pas un iPaaS généraliste : il n'y a pas d'exécution de code arbitraire ni de proxy réseau ouvert.
- Ce n'est pas un 2ᵉ moteur de planning, de notifications ou d'automatisation.
- Ce n'est pas une promesse d'intégration avec un fournisseur dont l'API n'est pas vérifiée ([08](08-partner-connectors.md)).
