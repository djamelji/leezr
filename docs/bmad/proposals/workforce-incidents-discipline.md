# Proposition d'architecture — Incidents professionnels et discipline (Workforce)

> Statut : **PROPOSITION, sans code** (2026-12-10). Soumise à l'arbitrage du propriétaire : c'est une extension ciblée de
> Workforce, aujourd'hui en stabilisation (ADR-561). Rédigée par Claude Code après audit du dépôt, revue par ChatGPT.

## 1. Besoin métier

Le propriétaire veut retrouver, dans la fiche collaborateur, les retards, incidents et avertissements, comme dans un
dossier RH. Aujourd'hui :

- les **anomalies de présence** (retards, départs anticipés, absences présumées, oublis de pointage) sont complètes :
  détection, justification, qualification, effets sur le temps et la paie (ADR-903 à 907) ;
- depuis ADR-962.74, elles sont visibles dans la fiche ; depuis 962.76, elles acceptent un justificatif ;
- **rien n'existe** pour un incident professionnel déclaré (réclamation client, sécurité, matériel, comportement) ni pour
  la discipline (avertissement, sanction, procédure, mise à pied). Seule trace : le préavis non dû pour faute grave
  dans les départs.

## 2. Concepts, à ne jamais confondre

| Concept | Nature | Source | Exemple |
|---|---|---|---|
| A. Anomalie de présence | Constat objectif | Planning × pointage (existant) | Arrivée 25 min après le début |
| B. Incident professionnel | Fait déclaré, à examiner | Manager, RH, module vertical | Réclamation client, casse de matériel |
| C. Justification | Explication du salarié et pièces | Salarié (existant pour A) | Attestation de retard de train |
| D. Procédure disciplinaire | Processus engagé par une personne habilitée | RH | Convocation à un entretien préalable |
| E. Sanction | Décision formelle issue d'une procédure | RH | Avertissement, mise à pied disciplinaire |

Règles :
- **Aucun automatisme** : ni « 3 retards → avertissement », ni « 3 avertissements → licenciement ».
- Une anomalie n'est pas une faute.
- Un incident déclaré n'est pas un fait établi.

## 3. Périmètre proposé

### MVP

1. **Incident professionnel (B)** :
   - déclaration par un manager ou les RH, avec une catégorie : client, sécurité, matériel, comportement, consigne, autre ;
   - champs : date des faits, date de connaissance par l'employeur, description, témoins, pièces (`QuarantinedUpload`) ;
   - **observations du salarié** : il est informé et peut répondre, par écrit et avec pièces ;
   - **qualification humaine** : classé sans suite, fait établi, ou fait établi transmis aux RH pour une suite disciplinaire.
2. **Sanction (E), dans sa forme minimale** :
   - avertissement ou autre sanction (libellés de l'échelle du règlement intérieur, donnée de l'entreprise) ;
   - motif, faits liés (incidents ou anomalies), date de notification ;
   - document généré depuis un modèle (moteur `DocumentTemplate` existant, nouveau type « courrier disciplinaire ») ;
   - remise au salarié.
3. **Délais** en **règles Market versionnées**, relues par le juriste, jamais codées :
   - prescription des faits (L1332-4, 2 mois) ;
   - délai de notification après entretien (L1332-2) ;
   - non-prise en compte d'une sanction de plus de 3 ans (L1332-5) ;
   - **sans règle validée, rien n'est contrôlé, et c'est dit**.
   - Contrôle : alerte « faits connus depuis plus de N jours » ; la prescription n'est jamais calculée sur une date inconnue.
4. **Fiche collaborateur** : une section « Incidents et sanctions », séparée de la présence ; nature et statut toujours
   affichés.
5. **Confidentialité et droits** :
   - permissions dédiées : `workforce.incidents_declare` (manager, son périmètre), `workforce.discipline_view` et
     `workforce.discipline_manage` (RH) ;
   - un manager voit les incidents qu'il a déclarés dans son périmètre, **jamais les sanctions** sans `discipline_view` ;
   - nouvelle catégorie de confidentialité `disciplinary` pour les documents ;
   - le salarié voit ses incidents qualifiés et ses sanctions notifiées, pas les brouillons.
6. **Audit** de chaque étape : déclaration, observation, qualification, sanction, notification, consultation de pièce.

### Reportable

- Procédure complète avec convocation et entretien préalable : modèles, délais de convocation, assistance.
- Mise à pied conservatoire (lien avec la paie : suspension de salaire) et disciplinaire (retenue).
- Lien vers un départ pour faute (motif personnel disciplinaire), en réutilisant `DepartureService` et `ExitSettlementEngine`.
- Signalements automatiques depuis les modules verticaux, par exemple une réclamation de livraison : ils créent un
  **incident B à qualifier**, jamais une sanction. Contrat d'intégration : le module vertical émet un événement et
  Workforce crée l'incident. Aucun moteur disciplinaire dans un vertical.
- Salariés protégés (représentants du personnel) : signalement et procédure spécifique.
- Effacement après 3 ans pour la prise en compte : indicateur « ne peut plus être invoquée », pas une suppression
  (la conservation des données relève d'une autre règle).

## 4. Modèle de données (MVP)

- `workforce_incidents` : company_id, employee_id, category, occurred_at, known_at, description, witnesses, status
  (`declared`, `awaiting_observations`, `qualified_no_action`, `qualified_established`, `referred`), declared_by,
  qualified_by, qualification_reason, lock_version.
- `workforce_incident_events` : append-only, comme `PresenceIncidentEvent`.
- `workforce_incident_documents` : pièces, stockage `QuarantinedUpload`, confidentialité `disciplinary`.
- `workforce_sanctions` : company_id, employee_id, kind (clé de l'échelle de l'entreprise), reason, facts (incidents
  et/ou anomalies de présence liés), decided_by, notified_at, generated_document_id, status (`draft`, `notified`, `cancelled`).
- Échelle des sanctions : réglage d'entreprise (libellés de son règlement intérieur), jamais une liste codée.
- Règles Market : `workforce.discipline_prescription_days`, `workforce.discipline_notification_delay`,
  `workforce.discipline_reference_years`.

## 5. Réutilisation de l'existant

`QuarantinedUpload`, `DocumentTemplate` / `GeneratedDocument`, `AuditLogger`, `DecisionProvider` (accueil : incidents
à qualifier), `RuleDefinitionRegistry` / `RuleValueValidator` (Market), `WorkforceAccess` (périmètres),
`NotificationTopicRegistry`, la fiche collaborateur (section), le `PresenceIncidentDrawer` comme modèle de drawer.

## 6. Arbitrages du propriétaire

1. **Autoriser l'extension ciblée de Workforce (ADR-561)** pour ce MVP, ou la reporter.
2. Périmètre MVP : incident, observations, qualification, sanction minimale, règles Market. Ou bien incident seul d'abord.
3. Qui déclare : les managers de proximité, ou les RH seulement.
4. Le salarié voit-il les incidents déclarés avant qualification ? (Proposition : oui, pour pouvoir répondre.)
5. Import des délais légaux (L1332-2, -4, -5) en règles Market : import réglementaire, donc décision explicite.
