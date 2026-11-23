# Workforce 6.0 · 11 — Notifications, automatisations et envois probants

## 1. Une seule chaîne : événement → règle → canal → preuve

```mermaid
flowchart LR
  EV["Événement de domaine<br/>(après commit, outbox)"] --> REG["WorkflowTriggerRegistry<br/>(existant, enrichi)"]
  REG --> AUTO["Automatisations Company<br/>conditions → actions"]
  REG --> HOOK["Webhooks sortants signés"]
  REG --> SYNC["Flux d'intégration<br/>(déclenchés par événement)"]
  AUTO --> ND["NotificationDispatcher<br/>(existant)"]
  ND --> C1["In-app + temps réel"]
  ND --> C2["E-mail"]
  ND --> C3["Push (PWA)"]
  ND --> C4["SMS"]
  ND --> C5["WhatsApp Business"]
  ND --> C6["Envoi probant / LRE"]
  C6 --> PR["Preuves<br/>stockées au coffre (DMS)"]
```

Les éléments **à ne pas dupliquer** :

- `NotificationDispatcher`, qui gère déjà in-app, SSE et e-mail, avec les préférences par sujet ;
- `WorkflowDispatcher` et `ActionExecutor` ;
- le coffre documentaire.

Un nouveau canal = **un adaptateur** derrière `NotificationDispatcher` (même motif que les paiements et la signature).

## 2. Déclencheurs à ajouter (aujourd'hui : 5, tous techniques)

`employee.created`, `employee.terminated`, `contract.signed`, `shift.published`, `shift.changed_after_publish`, `shift.swap_requested`, `leave.requested`, `leave.approved`, `leave.rejected`, `timesheet.submitted`, `timesheet.approved`, `payroll_period.frozen`, `payroll_period.acknowledged`, `payslip.published`, `document.expiring`, `integration.sync.failed`, `integration.conflict.opened`.

## 3. Actions à ajouter (aujourd'hui : `send_notification`, `webhook`, `log`)

| Action | Garde-fou |
|---|---|
| `create_task` (centre de demandes) | Assignée à un rôle ou une personne ayant le droit |
| `run_sync_flow` | Le flux doit appartenir à la Company ; les garde-fous de volume s'appliquent |
| `send_certified` | **Jamais automatique sans validation** : l'action crée un brouillon d'envoi à valider |
| `webhook` | Réécrite sur le service signé et protégé contre la SSRF ([07](07-universal-integration-engine.md) §4) |

Aucune action ne contourne un cas d'usage : une automatisation n'« approuve » pas un congé. Elle peut seulement notifier, créer une tâche ou déclencher un flux.

## 4. Scénarios de référence

| Scénario | Chaîne |
|---|---|
| Congé | `leave.requested` → tâche pour le manager → `leave.approved` → planning : bandeau d'absence et trou de couverture signalé → variables de la période → notification au salarié |
| Shift modifié | `shift.changed_after_publish` → validation (selon la politique) → publication → notification au salarié concerné (regroupée) |
| Contrat signé | `contract.signed` → fiche mise à jour → étape d'intégration suivante (ADR-796) |
| Paie | `payroll_period.frozen` → envoi au prestataire → `payroll_period.acknowledged` → bulletins → `payslip.published` → salarié |
| Échec de synchronisation | `integration.sync.failed` → alerte à l'administrateur des intégrations → reprise après correction |
| Remise d'un document | Document à remettre → envoi probant **validé par un humain** → preuves archivées au dossier |

## 5. Trois niveaux de communication, à ne jamais confondre

| Niveau | Exemples | Valeur | Affichage dans Leezr |
|---|---|---|---|
| **Notification ordinaire** | In-app, e-mail, push, SMS, WhatsApp | Information ; aucune preuve opposable | « Envoyé » / « Lu » (si le canal le permet) |
| **Accusé technique** | Accusé de dépôt SMTP, lecture in-app, accusé API du prestataire | Trace interne horodatée ; preuve faible | « Accusé technique du … » |
| **Service de confiance qualifié** | Lettre recommandée électronique qualifiée eIDAS (art. 44), signature qualifiée | Effet juridique équivalent au recommandé (LRE qualifiée) | « Recommandé électronique qualifié — preuve de dépôt / réception / refus » |

L'interface **n'emploie jamais** les mots « certifié » ou « recommandé » pour les deux premiers niveaux.

## 6. Prestataires (vérification ciblée)

| Canal | Prestataire candidat | Constat | Point d'attention |
|---|---|---|---|
| LRE qualifiée | **AR24** (Docaposte) | Prestataire qualifié eIDAS (art. 44), API d'intégration annoncée, **documentation et prix non publics** ([politique AR24](https://www.ar24.fr/wp-content/uploads/2023/06/Politique-et-pratiques-du-service-de-recommande-electronique_v1.0.8.pdf)) | **Consentement préalable obligatoire** du destinataire **particulier**, ce que sont les salariés ([guide DGE](https://www.entreprises.gouv.fr/files/files/Publications/2021/Guides/2021-lettre-recommandee-electronique-guide-pratique.pdf)) : il faut recueillir et stocker ce consentement avant tout envoi |
| Recommandé hybride | La Poste, Lettre recommandée en ligne | Envoi hybride (impression papier), API annoncée ([La Poste](https://www.laposte.fr/entreprise-collectivites/vos-envois-recommandes)) | Coût unitaire plus élevé, délai postal |
| WhatsApp | **WhatsApp Business Platform** (Meta Cloud API) | Messages modèles « utilitaires » facturés **à l'unité depuis le 1ᵉʳ octobre 2026**, même dans la fenêtre de 24 h. Tarif France entre 0,025 € et 0,03 $ selon les sources : **à confirmer sur la grille Meta** ([Meta pricing](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing)) | Numéro professionnel vérifié ; modèles approuvés par Meta ; consentement du salarié ; Meta est un sous-traitant hors UE à évaluer |
| SMS | Non étudié dans cette mission (Brevo, OVH, Twilio…) | — | À qualifier au lot 10 : coût par SMS, expéditeur alphanumérique, opt-out |
| Push | Web Push (VAPID) sur la PWA | Pas de fournisseur tiers obligatoire | Support iOS seulement pour une PWA installée |

## 7. Règles transverses

- **Préférences** : le salarié choisit ses canaux, sauf pour les communications obligatoires, que la Company marque « obligatoire » avec un canal minimal.
- **Coûts** :
  - SMS, WhatsApp et LRE sont **refacturés à l'usage**, avec un plafond mensuel par Company ;
  - un dépassement entraîne un blocage avec un avertissement, jamais une facture surprise ([13](13-pricing-packaging.md)).
- **Preuves** :
  - stockées au coffre (DMS), avec le type « preuve d'envoi » et une conservation selon le marché ;
  - liées au dossier du salarié ;
  - non modifiables (nouvelle version uniquement).
- **Sobriété** : regroupement des notifications de planning (outbox existante), heures calmes, pas de rafales.
