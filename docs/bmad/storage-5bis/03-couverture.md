# Lot 5 bis-2 — Couverture des producteurs de fichiers (ADR-963)

Classement des 30 producteurs de l'inventaire (`01-inventaire.md`). **Intégré** = écrit par `TenantStorage` (registre +
compteur sous verrou), avec la finalité qui décide du blocage. Aucun producteur tenant durable ne reste hors compteur.

| # | Producteur | Classement | Finalité / quota | Référence (suppression, réconciliation) |
|---|---|---|---|---|
| 1 | Documents entreprise | Intégré (5bis-1) | `optional` — bloquable | `company_documents.file_path` ; retrait ADR-771 → `retained` (hors quota, physique compté) |
| 2 | Dossier personne / ingestion onboarding | Intégré (5bis-1) | `optional`, ou `requested` (demande ouverte), `legally_due` (serveur) | `member_documents.file_path` |
| 3 | Dépôt RH pour un membre | Intégré (5bis-1) | idem #2 — contrôle faible corrigé | `member_documents.file_path` |
| 4 | Dépôt par le membre | Intégré (5bis-1) | idem #2 | `member_documents.file_path` |
| 5 | Documents générés (contrats, avenants, bulletins) | Intégré | contrat / avenant : `system_mandatory` ; génération libre : `system_optional` (bloquable) | `generated_documents.file_path` + copie coffre `member_documents` (même fichier, compté une fois) |
| 6 | Documents de sortie | Intégré | `legally_due` (R1234-9) | `generated_documents.file_path` |
| 7 | Lettres disciplinaires | Intégré | `system_mandatory` (pièce de procédure) | `generated_documents` + `workforce_discipline_case_documents.path` (même fichier) |
| 8 | Import bulletins : sources | Intégré | `system_mandatory` (remise du bulletin) | `payslip_import_items.source_file_path`, `payslip_import_pages.source_file_path` |
| 9 | Import bulletins : PDF extraits d'un ZIP | Intégré (réécriture en place) | `system_mandatory` | idem #8 |
| 10 | Segments reconstitués | Intégré (réécriture en place, croissance nette) | `system_mandatory` — **chemin corrigé** : écrits à la racine du disque (`dirname('')`), désormais sous `payslip-imports/{société}/{lot}/` | `payslip_import_items.file_path` |
| 11 | Bulletins publiés | Intégré (même fichier que le segment) | — | `published_payslips.file_path` (taille enregistrée toujours 0 : non comparée) |
| 12 | DSN : fichier | Intégré (régénération : ancien fichier libéré, même seconde : en place) | `system_mandatory` | `dsn_declarations.file_path` |
| 13 | DSN : copie transmise | Intégré — **préfixe société** ajouté | `system_mandatory` | `dsn_declarations.gateway_metadata.target_path` |
| 14-15 | DSN : retours, accusés (CCO/BAN/AEE) | Intégré — **préfixe société** ajouté | `system_mandatory` | `dsn_declarations.technical_receipt_path` / `business_report_path` |
| 16 | Documents signés et révisions PAdES | Intégré | `system_mandatory` | `workforce_signature_requests.signed_document_path` + `metadata.revisions[].path` |
| 17 | Préparation de signature (placeholder) | Intégré — **préfixe société** ajouté | `temporary` (hors quota commercial, libéré à la fin) | `signing_prep` du signataire |
| 18 | Justificatifs d'absence | Intégré (après antivirus) | `requested` si la politique de l'absence EXIGE le justificatif, sinon `optional` (bloquable) — addendum 3 | `workforce_absence_documents.path`, `workforce_leave_requests.metadata.justification.path` |
| 19 | Justificatifs d'incident de présence | Intégré (après antivirus) | `optional` (bloquable : le texte est exigé, la pièce est facultative) — addendum 3 | `workforce_presence_incidents.justification_document.path` |
| 20 | Pièces incident de travail / discipline | Intégré (après antivirus) — **préfixe société** ajouté | `legally_due` (procédure) | `workforce_work_incident_documents.path`, `workforce_discipline_case_documents.path` |
| 20b | Justificatif de note de frais | Intégré (après antivirus ; remplacement non conservé = croissance nette) | `requested` (la pièce dont le remboursement a besoin ; une seule par note, remplacée sans conservation : jamais un dépôt illimité) | `workforce_expenses.receipt_path` |
| 21 | Dépôts du portail onboarding (quarantaine) | **Temporaire** | quarantaine éphémère, jamais comptée ; le fichier définitif passe par #2 (pas de double comptage) | — |
| 22 | Export ZIP des données | **Temporaire** | `temporary` : enregistré, compté physiquement, hors quota, borné par le TTL et la purge existante | `company_data_exports.path` |
| 23 | Pièces jointes e-mail (boîte Platform) | **Global Platform** (exception documentée) | sans `company_id` : capacité globale, supervisée en 5bis-3 | `email_attachments` |
| 24 | Avatar utilisateur | **Global Platform** (exception documentée) | attaché à l'utilisateur, pas à une société | — |
| 25-30 | Polices, sauvegardes, sceau, corpus KALI, temporaires d'exploitation | **Global Platform** | hors tenant | — |

Fichiers antérieurs : jamais déplacés ; enregistrés par `storage:reconcile --apply` quand une ligne métier prouve leur
société ; les chemins historiques inattribuables restent des anomalies explicites (`orphan_file`, `unattributable_file`).
Réconciliation : surveillance quotidienne en prévisualisation (03h30) ; les corrections restent explicites (`--apply`).
