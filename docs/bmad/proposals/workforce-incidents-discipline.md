# Proposition d'architecture — Incidents professionnels et discipline (Workforce)

> Statut : **ACCEPTÉE par le propriétaire le 2026-12-10 (ADR-962.78)** : MVP complet. Avant cette date : proposition sans code (2026-12-10). Soumise à l'arbitrage du propriétaire : c'est une extension ciblée de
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

## 7. Décisions du propriétaire (2026-12-10)

1. Extension ciblée de Workforce autorisée (dérogation à ADR-561) : **MVP complet** (incident, observations, qualification, sanction minimale avec courrier, délais en règles Market, aucune sanction automatique).
2. Déclarants : **managers (dans leur périmètre) et RH**. Le manager ne voit jamais les sanctions sans `discipline_view`.
3. Le salarié **voit l'incident dès sa déclaration**, pour déposer ses observations et pièces avant la qualification.
4. Délais L1332-2, L1332-4 et L1332-5 : **proposés en règles Market à relire**. Rien n'est publié ni contrôlé sans validation juridique.

---

# Révision 2 (2026-12-10) — complément du propriétaire : automatisation configurable, registre des faits, communication légale

> Remplace le découpage « MVP / reportable » du §3 pour les points ci-dessous. Découpage révisé **D4 / D5 / D6**, soumis
> au propriétaire avant toute implémentation. D6 est conçu dès maintenant, implémenté après D4/D5.

## R1. Le registre des faits disciplinaires (cœur commun D4 / D5 / D6)

Pas de compteur remis à zéro. Chaque fait est une ligne traçable qui référence sa source, sans la copier :

`workforce_discipline_facts` : company_id, employee_id, `source_type` (`presence_incident` | `work_incident`), `source_id`,
`nature` (par exemple `late_arrival.unjustified`, `work_incident.safety`), `occurred_on` (date des faits), `known_on`
(date de connaissance par l'employeur), `state`, `procedure_id` (nullable), `sanction_id` (nullable), `state_reason`,
lock_version. Unique (company_id, source_type, source_id).

Cycle de vie (`state`), toujours dérivé ou décidé, jamais effacé :

| État | Sens | Comptabilisé pour un seuil ? | Invocable dans une procédure ? |
|---|---|---|---|
| `eligible` | Fait établi, non traité | Oui | Oui |
| `reserved` | Rattaché à une procédure en cours | Non (déjà pris) | Seulement dans CETTE procédure |
| `sanctioned` | A fondé une sanction notifiée | Non | Jamais pour une nouvelle sanction sur ces faits (non bis in idem). Invocable comme ANTÉCÉDENT si la sanction a moins de 3 ans (règle Market) |
| `time_barred` | Connu depuis plus de 2 mois sans procédure (règle Market) | Non | Non (antécédent seulement si sanctionné) |
| `invalidated` | Fait initial erroné (pointage corrigé, incident annulé) | Non | Non |
| `dismissed` | Fait réel, classé sans suite | Non | Non (décision motivée, tracée) |
| `contested` | Le salarié conteste ; requalification en cours | Non, gelé | Non tant que ce n'est pas tranché |

- Alimentation :
  - un incident de présence qualifié `unjustified` crée un fait `eligible` ;
  - un incident professionnel qualifié « fait établi » crée un fait `eligible` ;
  - une requalification (par exemple unjustified → justified) ou un fait disparu passe le fait en `invalidated`, avec la raison.
- La « remise à zéro » apparente n'est que l'exclusion des faits `reserved`, `sanctioned`, `time_barred`, `invalidated` et `dismissed`. L'historique reste entier.
- **Exclusivité** :
  - un fait n'appartient qu'à une procédure ouverte à la fois (verrou sur la ligne, passage atomique `eligible` → `reserved`) ;
  - pas de procédure concurrente sur les mêmes faits ;
  - à la clôture sans sanction, les faits redeviennent `eligible` ou passent en `dismissed` (choix motivé).
- La prescription se calcule sur `known_on`, jamais sur une date inconnue. Sans règle Market validée, elle n'est pas contrôlée et l'écran le dit.

## R2. D4 — Incidents professionnels

Inchangé par rapport au §3 MVP point 1 et aux décisions du §7 (managers et RH, salarié informé dès la déclaration). Un incident qualifié « fait établi » alimente le registre R1.

## R3. D5 — Procédures disciplinaires, sanctions, courriers

- `workforce_discipline_procedures` :
  - champs : company_id, employee_id, `origin` (`manual` | `policy_trigger`), `policy_rule_id`, `status`, opened_by, lock_version ;
  - statuts : `preparatory` (dossier préparatoire), `open`, `decided`, `closed_without_sanction`, `cancelled` ;
  - les faits reliés sont `reserved`.
- Examen humain obligatoire, rendu visible et contrôlé avant toute sanction :
  - les observations du salarié sont lues (accusé de lecture tracé) ;
  - la proportionnalité est motivée (champ obligatoire : faits retenus, antécédents invocables, motivation) ;
  - les antécédents proposés sont les seules sanctions de moins de N ans (règle Market) ; une sanction plus ancienne n'est jamais proposée.
- `workforce_sanctions` (§4), toujours liée à une procédure. Notifiée → faits `sanctioned`.
- Courrier : `DocumentTemplate` (nouveau type « courrier disciplinaire ») → `GeneratedDocument` validé.
- Envoi : voir R5. En attendant, remise en main propre contre signature (signature existante) ou téléchargement.

## R4. D6 — Politique disciplinaire Company et déclenchements automatiques (conçu maintenant, livré après D4/D5)

- `workforce_discipline_policy` (réglage d'entreprise, Réglages › RH) : `enabled` (désactivé par défaut), `rules[]`.
- `workforce_discipline_policy_rules` :
  - champs : natures comptées (une ou plusieurs, par exemple `late_arrival.unjustified` + `presence.unjustified_absence`), `threshold`, `window_days` (période d'observation glissante sur `occurred_on`), `action`, `notify` (rôles ou permission) ;
  - actions : `open_preparatory` (dossier préparatoire) ou `open_preparatory_with_draft` (+ projet d'avertissement au brouillon) ;
  - version de la règle conservée sur la procédure.
- Évaluation : à chaque fait devenu `eligible`, dans une transaction verrouillée par salarié.
  - Si les faits `eligible` de la fenêtre atteignent le seuil, et qu'aucune procédure `preparatory` ou `open` n'existe déjà sur ces faits ou pour cette règle et ce salarié : une procédure `preparatory` (origin `policy_trigger`) est créée, les faits deviennent `reserved`, les responsables habilités sont notifiés.
  - Idempotence : clé unique (règle, salarié, ensemble de faits).
- **Jamais de sanction automatique** : un projet d'avertissement reste un brouillon. Sa notification exige une personne avec `discipline_manage`, la motivation et l'examen des observations (R3).
- Aucun nouveau moteur : D6 réutilise R1 (faits), R3 (procédures), `NotificationTopicRegistry` et `DecisionProvider` (accueil).

## R5. Communication légale (future, hors périmètre)

Contrat d'intégration seulement, aucune implémentation et aucun prestataire :

- Interface Core `LegalDispatch` : envoyer(document validé, destinataire, mode `registered_ar`) → référence d'envoi. Événements de suivi en retour : `dispatched`, `delivered`, `returned`, avec les preuves archivées.
- Workforce dépend de l'interface, jamais d'un prestataire postal. Sans implémentation installée, l'action « Envoyer en recommandé » n'est pas proposée (l'écran le dit) ; la remise contre signature reste disponible.
- Un futur module horizontal (communication légale) fournira l'implémentation : API La Poste ou autre, preuves, suivi, archivage.

## R6. Contraintes réglementaires (rappel, toutes en règles Market versionnées)

Prescription (L1332-4), délai de notification (L1332-2), antécédents invocables (L1332-5), date des faits ≠ date de connaissance, proportionnalité motivée, examen des observations, validation humaine. Sans règle validée, rien n'est contrôlé et c'est dit. Aucun `if('FR')`.

## R7. Découpage révisé, soumis au propriétaire

- **D4** : incidents professionnels, plus le registre des faits R1 (alimenté par les incidents de présence non justifiés et les incidents professionnels établis).
- **D5** : procédures, sanctions, courriers, antécédents, règles Market (propositions à relire), contrat `LegalDispatch` sans implémentation.
- **D6** : politique Company, règles multi-catégories, seuils, fenêtres, déclenchement de dossiers préparatoires et de projets d'avertissement, notifications.

## R8. Décision du propriétaire sur la révision 2 (2026-12-10)

- Découpage D4 / D5 / D6 **validé** : D4 commence après la relecture de ChatGPT, puis D5 et D6, chacun recetté sur DEV.
- D6 : le projet d'avertissement en brouillon est **une option de chaque règle, désactivée par défaut**. Par défaut, un déclenchement ouvre seulement le dossier préparatoire.

---

# Révision 3 (2026-12-10) — corrections de la relecture ChatGPT (acceptées après confrontation au dépôt)

Prévaut sur R1 à R7 en cas de divergence.

**C1. Registre = projection disciplinaire**
- Une ligne référence sa source, elle ne la duplique pas.
- Unique (company_id, source_type, source_id).
- **Aucune reprise d'historique** : seuls les faits établis APRÈS l'activation du module alimentent le registre (date d'activation conservée). Rien n'est rendu éligible rétroactivement.

**C2. Contestation = dimension indépendante**
- `contested` est retiré des états.
- Colonnes `contest_status` (`none` | `open` | `upheld` | `rejected`), `contested_at`, `contested_by`, `contest_reason`, `contest_resolution`, `contest_resolved_at`, `contest_resolved_by`.
- Un fait `reserved` ou `sanctioned` peut être contesté sans perdre son rattachement ni son historique.
- Une contestation ouverte exclut le fait des déclenchements automatiques et impose un examen humain avant toute suite.

**C3. Antécédents**
- C'est la SANCTION antérieure non annulée qui est l'antécédent, jamais une réutilisation des faits.
- La limite réglementaire s'apprécie à la date d'engagement des nouvelles poursuites (`proceedings_started_at`).
- Trois listes distinctes à l'écran : faits fondant la procédure, antécédents invocables, historique non invocable.
- L'expiration d'un antécédent n'efface aucune donnée.

**C4. Dates et délais**
- `occurred_on` sert à la fenêtre organisationnelle (D6) ; `known_on` sert au contrôle réglementaire.
- `known_on` est saisi, jamais déduit de la date de création ; ses corrections sont tracées (événement).
- Délais Market exprimés avec leur unité (`{value, unit: day|month|year}`), calculés en calendrier (addMonths, addYears), jamais convertis en jours.
- Sans règle validée :
  - l'écran affiche « contrôle réglementaire non disponible » ;
  - préparation et examen humain restent possibles ;
  - aucune éligibilité juridique déclarée ;
  - déclenchements automatiques suspendus.

**C5. Cycle de vie distinct**
- Étapes : dossier préparatoire → engagement de la procédure (`proceedings_started_at`, selon le workflow) → décision humaine → sanction prononcée (`pronounced_at`) → notification (suivi séparé) → clôture.
- Un dossier préparatoire automatique n'engage pas de poursuites et n'est jamais présenté comme interrompant la prescription.
- Les faits passent en `sanctioned` dès la sanction PRONONCÉE, sans attendre la preuve de réception.
- Un courrier au brouillon n'est pas une sanction.

**C6. D6, garanties supplémentaires**
- Politique désactivée par défaut, avec date d'effet : aucun déclenchement rétroactif silencieux.
- Prévisualisation avant activation (« qui déclencherait aujourd'hui »).
- Instantané de la règle sur le dossier.
- Modifier ou désactiver la politique ne touche pas les dossiers existants.
- L'exclusivité porte sur les FAITS.
- Un nouveau fait survenu pendant une procédure reste visible, « à traiter », jamais ajouté automatiquement aux griefs.
- Réévaluation lors d'une requalification, de la résolution d'une contestation, d'une annulation, d'une clôture sans sanction ou d'un changement de politique.
- Une clôture sans sanction ne recrée pas le même dossier : les faits ne sont libérés que par une décision explicite et motivée.

**C7. Communication légale**
- PAS de contrat Core `LegalDispatch` maintenant (R5 annulé) : spéculatif, et ADR-566 interdit les coquilles.
- D5 conserve le document validé et enregistre la notification réelle : mode, date, preuve éventuelle.
- La notification manuelle est traçable, avec envoi, distribution, retour et réception distingués.
- Le point d'intégration futur est le document généré. Le contrat sera introduit par le futur module horizontal.

**C8. Permissions séparées**
- `workforce.incidents_declare`
- `workforce.discipline_facts_review` (examiner, qualifier)
- `workforce.discipline_view` (consulter les dossiers)
- `workforce.discipline_open` (engager)
- `workforce.discipline_decide` (prononcer)
- `workforce.discipline_notify`
- `workforce.discipline_policy_manage`

L'information du salarié dès la déclaration n'expose ni les témoins (tiers), ni les pièces confidentielles, ni les éléments marqués non communicables : seuls la nature, la date, la description qui lui est destinée et ses propres observations sont visibles.

**C9. Tests structurants**

La liste de la relecture est reprise telle quelle :
- 3 faits → 1 dossier ;
- fait contesté : aucun déclenchement ;
- fait prescrit exclu ;
- règle absente : contrôle indisponible ;
- concurrence : aucun doublon ;
- faits sanctionnés exclus ;
- nouveaux faits pendant une procédure ;
- aucune boucle après une clôture ;
- annulation ou contestation d'une sanction ;
- modification ou désactivation de la politique ;
- cloisonnement multi-tenant ;
- confidentialité des documents ;
- aucune modification automatique de la paie ou du contrat.

**Découpage final**
- D4 : incidents professionnels et registre des faits (transitions `reserved` / `sanctioned` inactives jusqu'à D5).
- D5 : procédures, sanctions, documents, notifications manuelles.
- D6 : politiques Company et déclenchements préparatoires.
- LRAR : chantier horizontal ultérieur.
