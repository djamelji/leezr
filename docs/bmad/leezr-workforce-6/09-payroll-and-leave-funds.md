# Workforce 6.0 · 09 — Paie externalisée et caisses de congés

## 1. Position : Leezr prépare, le logiciel certifié calcule

Leezr **ne calcule pas** les cotisations françaises dans 6.0. Or le dépôt contient déjà un moteur de calcul :

- `PayrollCalculationEngine` : réductions RGDU, régularisations, anomalies ;
- les règles de conventions collectives ;
- des déclarations DSN.

Ce moteur n'a **aucune conformité certifiée**, et un cycle « calculé » sur DEV n'est plus supprimable (mémoire, leçon de la recette paie).

> **Consolidation du 2026-11-23** : le propriétaire demande une **décision produit spécifique** avant tout gel, retrait ou remplacement de ce moteur. La proposition ci-dessous reste une proposition (D-4, arbitrage du propriétaire). D'ici là, **rien n'est désactivé**.
>
> **Un PDF importé n'est pas automatiquement un bulletin réglementairement valide.** Leezr le rapproche, le classe et le publie comme **document reçu du prestataire**, sans en garantir la conformité.

**Décision proposée (D-4)** :

| Élément existant | Devenir |
|---|---|
| `PayrollRun`, `PayrollLine` | Gardés, renommés fonctionnellement **« Période de pré-paie »** et **« Variables »** |
| `PayrollCalculationEngine` (cotisations) | **Gelé** : plus aucune extension. Masqué derrière un drapeau Platform, désactivé par défaut pour toute nouvelle Company. Retrait à planifier après l'inventaire des Companies qui l'utilisent (DEV : société 1). |
| DSN (`DsnDeclaration`) | **Gelée** : la DSN est produite par le logiciel de paie. On conserve en lecture l'historique existant. |
| Conventions collectives (`ConventionCollective*`) | Gardées **pour le temps de travail et les contrôles** (déjà utilisées par l'assistant Workforce), **jamais** pour la paie |
| Import des bulletins (DMS M5.2) | Gardé : c'est le retour de paie par défaut |

## 2. Processus cible

```mermaid
flowchart LR
  subgraph Leezr["Leezr (maître)"]
    T["Temps validés<br/>(feuilles approuvées)"]
    A["Absences et congés<br/>approuvés"]
    E["Éléments variables<br/>primes · acomptes · indemnités"]
    C["Contrats et statuts<br/>entrées · sorties · avenants"]
    V["Période de pré-paie<br/>contrôles · manquants · gel"]
  end
  subgraph Presta["Logiciel ou cabinet de paie (maître)"]
    CALC["Calcul<br/>cotisations · net"]
    DSN["DSN<br/>caisses de congés"]
    BUL["Bulletins PDF"]
  end
  T --> V
  A --> V
  E --> V
  C --> V
  V -- "export : API ou fichier<br/>idempotent par période" --> CALC
  CALC -- "accusé · rejets · corrections" --> V
  CALC --> DSN
  CALC --> BUL
  BUL -- "API ou dépôt PDF<br/>rapprochement M5.2" --> P["Publication sécurisée<br/>Mes bulletins"]
```

### Étapes et garde-fous

| Étape | Règle | Existant réutilisé |
|---|---|---|
| 1. Collecte | Seuls les temps **validés** et les absences **approuvées** entrent | Feuilles de temps (ADR-697-700), congés |
| 2. Contrôles | Liste des manquants : salarié sans matricule, contrat sans type, feuille non validée, absence sans justificatif obligatoire | Exigences par poste (ADR-817), anomalies de temps |
| 3. Gel | La période passe en `frozen`. Toute modification ultérieure crée une **régularisation** sur la période suivante, jamais une réécriture silencieuse. | Grand livre avec contre-passation (`StornoLedgerEntryUseCase`) |
| 4. Envoi | Lot idempotent (`period_id` + version) ; un renvoi ne duplique rien | Moteur ([07](07-universal-integration-engine.md)) |
| 5. Accusé | Statuts `sent`, `acknowledged`, `rejected` (avec motif par ligne) | — |
| 6. Corrections | Une ligne rejetée retourne dans la file de la Company avec le message du prestataire | Centre de demandes (lot 4) |
| 7. Bulletins | Rapprochement déterministe ; toute incertitude part **en revue**, jamais chez le mauvais salarié | DMS M5.2 |
| 8. Publication | Notification au salarié, accès dans Mes bulletins, journal de consultation | Existant |
| 9. Historique | Période, versions envoyées, accusés, fichiers, sous une conservation légale paramétrée par le marché | Markets |

## 3. Variables : contrat de données

Le format est **neutre**, ce qui permet à tous les connecteurs de mapper le même modèle.

| Famille | Exemples | Unité |
|---|---|---|
| Heures | normales, supplémentaires par taux (25 %, 50 %), nuit, dimanche, jours fériés | heures décimales |
| Absences | congés payés, RTT, maladie (motif **sensible**, réduit à « maladie » sans détail), sans solde | jours ou heures + dates |
| Primes et indemnités | panier, découcher, salissure, prime ponctuelle | montant ou quantité |
| Acomptes | montant, date | montant |
| Mouvements | entrée, sortie, changement de contrat ou de temps de travail | dates + références |

La **qualification** (« ces heures sont supplémentaires à 25 % ») vient du moteur de temps existant. Leezr ne transmet **pas de taux de cotisation**.

## 4. Alternatives par fichier

Elles s'appliquent lorsque l'API n'est pas accessible, ce qui est le cas le plus fréquent au départ.

- **Modèles d'export par logiciel** : colonnes et codes de rubrique propres au client, mappés une fois dans le connecteur universel.
  - Un format est **fourni par le client ou son cabinet**, jamais deviné.
- **Dépôt SFTP planifié**, ou téléchargement manuel avec accusé.
- **Retour** : dépôt du journal de paie (CSV) pour le rapprochement des montants nets si le client le souhaite, puis dépôt des PDF.

## 5. Caisses de congés payés

Constat (voir [08](08-partner-connectors.md)) :

- **Aucune API directe** n'existe pour l'entreprise ou un éditeur RH.
- Les caisses BTP, transport et ports reçoivent la **DSN** par l'UCF CIBTP, avec un routage par « code caisse ».
- Depuis février 2026, les RIB des salariés passent exclusivement par l'espace sécurisé de la caisse ou son application.

Rôle de Leezr :

1. porter, dans les données du contrat ou de la Company, **l'affiliation à une caisse** et son code, comme donnée de marché (Markets, pas de `if('FR')`) ;
2. transmettre au logiciel de paie des absences « congés payés caisse » **distinctes** des congés payés ordinaires ;
3. afficher au salarié que ses congés sont versés par la caisse, sans calculer l'indemnité ;
4. ne **jamais** collecter le RIB du salarié pour la caisse.

**Pertinence** : élevée pour le JobDomain Logistique, avec les caisses transport (CICPRR, CICPRM, CICPRP) et la manutention portuaire.

## 6. Risques

| Risque | Parade |
|---|---|
| Variables envoyées deux fois | Idempotence par période et version ; le prestataire voit un renvoi, pas une nouvelle période |
| Modification après envoi | Gel puis régularisation ; le cockpit signale « modifié après envoi » |
| Mauvais bulletin chez le mauvais salarié | Rapprochement déterministe M5.2, revue humaine en cas de doute |
| Confusion des responsabilités | Écran « Qui calcule ? » dans la connexion : le prestataire est indiqué comme maître des cotisations et des bulletins |
| Perception « Leezr fait la paie » | Vocabulaire produit : « Préparation de la paie », jamais « Paie » seul (à harmoniser dans la nav) |
