# Lot 5 bis — Inventaire du stockage (lecture seule, 2026-12-11)

Cet inventaire a été établi par lecture du code. Ses points clés ont été vérifiés directement :
- `StorageQuotaService::totalUsedBytes` ;
- l'écriture double de `GenerateDocumentUseCase` ;
- le contrôle faible de `UploadMemberDocumentUseCase`.

## Constat principal

Le quota ne compte que la **somme en direct** de `member_documents.file_size_bytes` et de `company_documents.file_size_bytes` (`app/Core/Storage/StorageQuotaService.php:64`).
- Seuls 4 chemins contrôlent le quota.
- L'un d'eux, `UploadMemberDocumentUseCase:35`, ne contrôle que l'état « déjà bloqué », sans tenir compte de la taille ajoutée.
- La plupart des autres fichiers d'une entreprise ne sont **ni comptés ni contrôlés**.

## Disques

| Disque | Emplacement |
|---|---|
| `local` (défaut) | `storage/app/private` |
| `public` | `storage/app/public`, servi sous `/media` |
| `quarantine` | `storage/app/quarantine` |

Les fichiers générés utilisent `config('documents.generated_disk', 'local')`, et la DSN `workforce.dsn.file_disk`. Le disque `s3` est configuré mais inutilisé.

Il n'existe aucune racine par entreprise : le préfixe `{company}` ne figure que dans les chemins, et il manque pour :
- `work-incidents/` et `discipline/` ;
- `signature-prep/` ;
- `workforce/dsn/transmitted` et `workforce/dsn/returns` ;
- `email-attachments/` et `avatars/`.

## Producteurs

**Légendes**
- **Quota** : contrôle de quota appliqué.
- **U** : dépôt par un utilisateur.
- **S** : fichier produit par le système.
- **Oblig.** : document obligatoire ou réglementaire.

| # | Producteur | Disque | Taille enregistrée | Quota | U/S | Oblig. |
|---|---|---|---|---|---|---|
| 1 | Documents entreprise (`UploadCompanyDocumentUseCase:105`) | local | `company_documents.file_size_bytes` | oui (`checkDelta`) | U | parfois |
| 2 | Dossier personne / ingestion onboarding (`SubjectDocumentUploadService:67/74`) | local | `member_documents` | oui (`checkDelta`), sauf l'attestation France Travail, exemptée car légalement due | U | oui |
| 3 | Dépôt admin pour un membre (`UploadMemberDocumentUseCase:52`) | local | `member_documents` | **faible** (état « bloqué » seul) | U | oui |
| 4 | Dépôt par le salarié lui-même (`UploadOwnDocumentUseCase:118`) | local | `member_documents` | oui | U | oui |
| 5 | Documents générés : contrats, avenants, bulletins (`DocumentPdfGenerator:32`) | gen | `generated_documents` **et** `member_documents` (même fichier) | non | S | oui |
| 6 | Documents de sortie (`ExitDocumentService:115`) | gen | `generated_documents` | non | S | oui |
| 7 | Lettres disciplinaires (`DisciplineLetterService:81`) | gen | `generated_documents` + `discipline_case_documents.size` (même fichier) | non | S | oui |
| 8-11 | Import de bulletins : sources, ZIP, segments, publication | local | JSON seulement / aucune / `published_payslips.file_size_bytes` toujours à 0 | non (plafonds fichiers et pages seulement) | U/S | oui |
| 12-15 | DSN : fichier, copie transmise, retours, accusés | local | aucune | non | S | oui |
| 16-17 | Documents signés et révisions PAdES ; fichiers de préparation | gen | aucune (taille calculée puis perdue) | non | S | oui |
| 18-20 | Pièces Workforce : absence, incident de présence, incident de travail, discipline, absence (fichier), note de frais | quarantine → local | colonnes `size` / JSON | non | U | partiel |
| 21 | Dépôts du portail onboarding | quarantine | JSON | contrôlé seulement à l'ingestion (#2) | U | oui |
| 22 | Export ZIP des données de l'entreprise | local | `company_data_exports.size_bytes` | non | U/S | non |
| 23 | Pièces jointes e-mail (boîte Platform) | local | `email_attachments.size_bytes`, sans `company_id` | non | U/S | non |
| 24 | Avatar utilisateur | public | aucune | non | U | non |
| 25-30 | Fichiers Platform et d'exploitation : polices, sauvegardes, sceau, corpus KALI, fichiers temporaires | divers | — | sans objet | S | non |

Les PDF de factures et d'avoirs sont rendus à la volée : rien n'est stocké.

## Mesure actuelle

- Il n'existe aucun compteur ni cache. Chaque contrôle fait une somme en direct sur 2 tables.
- `usage_snapshots.storage_bytes` est rempli chaque nuit avec la même somme. Il sert à l'analytique, pas au contrôle.
- **Quota** : `plans.limits.storage_quota_gb` (starter 1 Go, pro 20 Go, business 100 Go ; défaut 1). Il n'existe ni add-on de stockage ni dérogation par entreprise.
- Il n'existe **aucune réconciliation** comparant les tailles enregistrées au disque.

**Volumes réels** (lecture seule, agrégats) :

| Environnement | Comptés | Non comptés |
|---|---|---|
| DEV | environ 3,8 Mo | 4,7 Mo de documents générés, 6,8 Ko d'exports |
| PROD | environ 4 Ko | — |

Recompter n'aura donc aucun impact commercial.

## Écarts

1. **Fichiers non contrôlés** : producteurs #5 à #23, et #3 contrôlé faiblement.
2. **Octets présents mais non comptés** :
   - les versions de documents (`document_versions`) ;
   - les documents générés hors coffre, les documents signés et leurs révisions ;
   - l'import de bulletins et la DSN ;
   - les pièces Workforce et les exports.
3. **Tailles non enregistrées** : `published_payslips` (toujours 0), import de bulletins, DSN, documents signés, avatars. Certaines tailles n'existent que dans du JSON.
4. **Taille contrôlée ≠ taille enregistrée** : `SubjectDocumentUploadService` contrôle la taille brute mais enregistre la taille du PDF après traitement.
5. **Risques de double comptage** (dans un « somme de toutes les tables ») : le même fichier est référencé par :
   - `generated_documents` et `member_documents` ;
   - le document de procédure disciplinaire et le document généré ;
   - `published_payslips` et le segment d'import ;
   - une version issue d'une fusion de dossiers.
6. **Fichiers orphelins** :
   - suppression d'une entreprise (aucun fichier n'est purgé) ;
   - versions laissées après la suppression d'un document ;
   - suppression d'un document généré qui laisse une ligne `member_documents` pointant vers un fichier absent, et encore comptée ;
   - régénération de la DSN (l'ancien fichier est orphelin) ;
   - segment de bulletin réécrit sur place ;
   - fichier de préparation PAdES non nettoyé ;
   - ancien avatar ;
   - pièces jointes e-mail jamais rattachées ;
   - chemins sans préfixe d'entreprise, qu'aucun balayage du disque ne peut attribuer.
7. **Documents obligatoires** : une seule exemption existe côté serveur (l'attestation France Travail). Les pièces demandées par l'employeur (#2 à #4) sont bloquées comme n'importe quel dépôt.
