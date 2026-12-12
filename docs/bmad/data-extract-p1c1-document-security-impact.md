# P1c-1 — Sécurité documentaire de l'export : analyse d'impact (lecture seule, 2026-12-12)

> Préalable à la décision **D2** du propriétaire. **Aucun code ni aucune archive n'a été modifié.** Bloquant avant toute mise en PROD de l'export étendu.

## 1. Le problème, en une phrase

Le jeu historique `core.documents:documents` (ouvert depuis l'ADR-846, remis au propriétaire ou à un destinataire exceptionnel) livre **tous** les fichiers de quatre sources. Il ne tient compte ni des droits du domaine qui les a produits (paie, sortie, discipline…), ni de la règle « jamais à son propre sujet ».

| Source | Contenu réel |
|---|---|
| `member_documents` | Pièces des membres, dont des documents **publiés par d'autres domaines** : documents de sortie officiels, documents signés versés au coffre |
| `company_documents` | Documents de l'entreprise |
| `generated_documents` | **Tous** les documents générés |
| `published_payslips` | Bulletins publiés |

## 2. Producteurs de documents générés (inventaire du code)

Tous passent par `GenerateDocumentUseCase`.

| Producteur | `subject_type` | Domaine d'origine et droit de l'application | Origine déterminable ? |
|---|---|---|---|
| Contrats (`ContractController`) | `contract` | Contrat ; la rémunération est masquée sans `compensation_read` à l'écran, mais **le PDF contient le salaire** | Oui (sujet) |
| Avenants (`AmendmentService`) | `contract_amendment` | Avenant ; mêmes valeurs de rémunération | Oui (sujet) |
| Bulletins, brouillons et officiels (`Generate*PayslipsUseCase`) | `payroll_line` | Paie (`compensation_read`) | Oui (sujet) |
| Documents de sortie (`ExitDocumentService`) | **`employee`** | Paie de sortie (`compensation_read`), soumis à validation | Oui, par le **code de modèle** (`ExitDocumentTemplateSeeder::CODES`) et les versions de `workforce_exit_documents` |
| Lettres disciplinaires (`DisciplineLetterService`) | **`employee`** | Discipline (sensible, `workforce_discipline.*`, jamais à son propre sujet) | Oui, par **référence inverse** (`workforce_discipline_case_documents.generated_document_id`) |
| Documents RH génériques (`WorkforceDocumentController`, `BulkGenerateDocumentUseCase`) | `employee`, `contract`… | Dossier RH (`workforce.view` + périmètre employé) | Par défaut, s'il n'appartient à aucun domaine ci-dessus |

**Chemins indirects :**
- **Documents signés** : `generated_documents.member_document_id` (coffre), signatures (`workforce_signature_requests.generated_document_id`) ;
- **Documents de sortie officiels** : `workforce_exit_documents.official_member_document_id` (document du membre) ;
- **Versions documentaires** : `document_versions` (métadonnées exportées, fichiers non livrés) ;
- **Pièces des domaines** (déjà sous leur verrou) : discipline, incidents, absences, imports de bulletins, DSN.

## 3. Règle proposée (universelle, sans liste d'exceptions dans le Core)

**Un document hérite des restrictions de son domaine d'origine.**

1. Chaque module producteur déclare, via son manifeste (`dataExtract`), un **résolveur d'origine** : « ces documents sont à moi ». Il les reconnaît par sujet, code de modèle ou référence inverse, et indique sa classification, sa permission, son périmètre et sa restriction individuelle. Le Core ne connaît aucun domaine.
2. Le jeu `core.documents:documents` ne livre un fichier que si **aucun** domaine ne le revendique (document neutre), ou si le destinataire remplit **toutes** les conditions du domaine qui le revendique. Le fichier est alors livré par ce domaine, ou avec ses conditions.
3. **Un document revendiqué par plusieurs domaines** exige l'intersection de leurs conditions. **Une origine indéterminable** sur une source à risque (par exemple un document généré `employee` sans modèle connu) est refusée par défaut, ou soumise à une règle validée par le propriétaire.
4. Le module Documents n'élargit jamais les droits du module producteur.

## 4. Impact par profil (si la règle est appliquée)

| Destinataire | Aujourd'hui | Après |
|---|---|---|
| Propriétaire de l'entreprise (droits complets) | Tout | Tout ce que ses droits ouvrent. Les jeux sensibles et confidentiels suivent la politique d'exposition (D1) : tant qu'ils sont fermés, **bulletins, documents de sortie, contrats avec salaire et lettres disciplinaires sortent de l'archive par défaut**. **Changement visible.** |
| Destinataire exceptionnel (procédure plateforme) | Tout (réserve R1) | Selon ses droits et la politique. Typiquement : documents neutres et RH ; jamais son propre dossier disciplinaire. |
| Responsable RH sans droit rémunération | (ne peut pas demander : export réservé au propriétaire) | Inchangé |
| Manager, salarié | (ne peut pas demander) | Inchangé ; l'extraction individuelle est un chantier distinct |

**Conséquence à arbitrer.** Avec les jeux confidentiels fermés (D1), l'archive du propriétaire **perd des fichiers qu'elle contenait** (bulletins, contrats, documents de sortie). Pour ne pas dégrader l'export historique du propriétaire, deux options :
- **(a)** ouvrir d'abord les jeux confidentiels (D1) pour le propriétaire ;
- **(b)** traiter le propriétaire de l'entreprise comme détenteur de tous les droits de l'entreprise (c'est déjà le cas en RBAC), en n'appliquant la politique d'exposition qu'aux jeux **sensibles**.

**Recommandation : (a)**, explicite et traçable.

## 5. Archives existantes

- **DEV** : 0 archive d'entreprise (`company_data_exports` vide).
- **PROD** : **non inventoriée** (aucun accès PROD dans ce lot). Je propose un inventaire en **lecture seule**, avec votre accord : nombre d'archives disponibles, statut, demandeur ou destinataire, date d'expiration, version du format. Seulement des comptes, sans aucun contenu.
- **Format** : l'archive contient `documents/index.csv` (sorte, identifiant, fichier). On peut donc déterminer **a posteriori** quelles catégories une archive contient, en rapprochant les identifiants des producteurs.
- **Proposition** : toute archive encore téléchargeable qui contient un document revendiqué par un domaine restreint est **refusée au téléchargement** (même mécanisme que l'ADR-966.8), avec une nouvelle génération sécurisée. **Aucune révocation ni modification en PROD sans votre autorisation.**

## 6. Décisions demandées au propriétaire

1. Valider la règle « un document hérite des restrictions de son domaine d'origine » (§3), y compris le refus par défaut d'une origine indéterminable.
2. Choisir l'option (a) ou (b) pour l'archive du propriétaire (§4).
3. Autoriser l'inventaire PROD en lecture seule des archives encore téléchargeables (§5).
4. Valider le refus au téléchargement des anciennes archives concernées (§5).
