# Data Extract Engine — rapport consolidé P1b (2026-12-12)

> État réel sur DEV au commit P1b-7e. Décisions détaillées : ADR-966 à ADR-966.15 (`04-decisions.md`).
> Rien de ce qui est décrit ici n'est en PROD.

## 1. Pour le propriétaire, en une page

L'export complet de l'entreprise couvre désormais **111 des 139 structures de données** de l'entreprise : 80 % en couverture technique, contre 6 % avant le chantier. Chaque table est soit exportée, soit classée avec un motif, et un test le vérifie à chaque exécution.

Les données confidentielles et sensibles sont **prêtes, mais fermées** :
- confidentielles : paie, rémunération, actes, soldes de tout compte ;
- sensibles : discipline, santé, fiscalité, géolocalisation.

Rien n'en sort tant que vous ne décidez pas de les ouvrir. Ce que reçoit aujourd'hui un export par défaut : **86 structures sur 139 (62 %)**.

**Trois décisions vous reviennent**

| # | Décision | Pourquoi c'est à vous | Recommandation |
|---|---|---|---|
| D1 | Ouvrir, jeu par jeu, les 11 jeux confidentiels et sensibles | Politique de confidentialité (données de paie, de santé, disciplinaires) | Ouvrir d'abord les jeux confidentiels (paie, rémunération, actes, soldes), qui ne servent qu'aux détenteurs du droit rémunération sur toute l'entreprise. Garder les jeux sensibles fermés jusqu'au cadrage de l'extraction individuelle. |
| D2 | **Documents historiques par catégorie** : **BLOQUANT avant toute mise en PROD de l'export étendu** | Le jeu historique (ouvert depuis l'ADR-846) livre **tous** les documents générés : lettres disciplinaires, documents de sortie, bulletins. Il le fait sans les droits de leur domaine, ni la règle « jamais à son propre sujet ». | Un document hérite des restrictions de son domaine d'origine (règle universelle, P1c). Restituer l'impact exact sur les archives encore téléchargeables avant de changer quoi que ce soit. |
| D3 | Correctif applicatif des **montants des actes** | Change ce que voient les managers à l'écran | Sans droit rémunération, garder actes, quantités, dates et statuts, et masquer les montants, totaux, tarifs individuels et le type de rémunération. Une seule projection pour l'écran, l'API et le CSV. Le salarié garde ses propres montants. |

## 2. Couverture mesurée

| Statut | Nombre |
|---|---|
| Complètes et accessibles par défaut | 86 |
| Complètes mais verrouillées (confidentiel ou sensible, fermées) | 25 |
| Partielles (colonnes encore retenues, voir §4) | 23 |
| Référentiels restants | 4 |
| Extraction individuelle future (`notification_events`) | 1 |
| Exclusions définitives (technique, secret, interne plateforme) | 65 |

- Couverture technique : 111/139 = **79,9 %**.
- Accessibilité effective par défaut : 86/139 = **61,9 %**.
- Ne jamais annoncer 100 % tant que les partielles et les référentiels ne sont pas traités.

## 3. Garanties construites

| Garantie | Mécanisme | ADR |
|---|---|---|
| Fermé par défaut | `ExposurePolicy` : confidentiel et sensible fermés sans décision explicite dans la config (jamais lue depuis une requête) | 966.8 |
| Droit métier | La permission de l'application, « a\|b » si l'application accepte l'une ou l'autre | 966.10, 966.13 |
| Périmètre | La règle « voir tout le monde » du module (`WorkforceAccess::viewAllWith`) : un droit tenu sur une équipe n'ouvre jamais l'entreprise | 966.12 |
| Jamais à son propre sujet | Retrait de tous les dossiers du destinataire avec leurs relations ; mention constante, sans compte ; empreinte revérifiée au téléchargement | 966.13 |
| Révocation | Revérification avant chaque jeu gardé pendant la génération, puis au téléchargement ; une révocation gagne toujours ; un export révoqué n'est jamais ressuscité | 966.8, 966.10 |
| JSON | Seules les clés classées sont exportées ; toute clé inconnue est déclarée (nom seulement), jamais sa valeur | 966 P1b |
| Fichiers | `FileInclusion` : chemin canonique, propriété du tenant, intégrité SHA-256, budget de taille, états déclarés | 966 P1b-4 |
| Retenue et manque | Une retenue de politique ou de droit est une exclusion déclarée, pas un manque ; elle ne rend pas l'archive partielle | 966.9 |
| Traçabilité | La géolocalisation exportée est journalisée (nombre et destinataire, jamais les coordonnées) | 966.14, 966.15 |

## 4. Reste à faire, explicitement non résolu (P1c)

- **Partielles, données de rémunération encore retenues** :
  - indemnités des fonctions (`allowance_cents`) ;
  - taux horaire par défaut des postes ;
  - métadonnées des bulletins publiés ;
  - instantanés de paie (`exported_snapshot`, `policy_snapshot`, `compensation`, `timesheet`, `export_payload`, `calculation_snapshot`, `payload_snapshot`).
- **Partielles, données sensibles encore retenues** :
  - justification libre et document des incidents de présence ;
  - valeurs des champs sensibles, chiffrés ou restreints, et historique de ces champs ;
  - réponses d'onboarding confidentielles ;
  - divulgations indirectes `reduced_*` du grand livre des congés.
- **Colonnes absentes des formats historiques figés** (`invoices.csv`, `subscriptions.csv`, `workforce_employees`, contrats, entreprise) : manifeste v2.
- **4 référentiels**, versions documentaires antérieures (fichiers), registre des fichiers.
- **Brouillons de l'assistant** : contenu retenu (classification héritée du domaine non enregistrée).
- **Extraction individuelle** (notifications, droit d'accès du salarié) : procédure distincte à cadrer, sans divulgation de tiers ; ce n'est pas le format d'archive P1c.
- **Architecture** : distinguer contractuellement trois périmètres de récupération (entreprise, périmètre métier, individuel) ; l'extraction par module relève de P2.

## 5. Proposition de découpage P1c (soumise avant de commencer)

| Lot | Contenu | Bloquant PROD |
|---|---|---|
| P1c-1 | **Sécurité documentaire** : héritage des restrictions du domaine d'origine pour chaque document. Couvre les documents générés, signés, versions et métadonnées. Inventaire des archives encore téléchargeables. Impact restitué au propriétaire avant tout changement (D2). | **oui** |
| P1c-2 | Invariant contractuel des périmètres : chaque jeu déclare entreprise, périmètre métier ou individuel ; aucune absence de déclaration ne vaut « toute l'entreprise ». | oui |
| P1c-3 | Manifeste v2 : colonnes absentes des formats figés, libellés fournis par les modules, intégrité SHA-256 de chaque fichier, référentiels. | non |
| P1c-4 | Partielles de rémunération et sensibles (§4), chacune sous le verrou de son domaine. | non |
| P1c-5 | Volumes : archives multi-volumes, nettoyage des fichiers temporaires après une interruption brutale. | non |
| P1c-6 | Traçabilité des calculs historiques (instantanés classés), sans recalcul avec les règles actuelles. | non |

## 6. P1c-4 (ADR-966.30) — partielles résolues

- **Avant :** 28 structures partielles et 4 référentiels en attente ; couverture technique 76,3 %, accessibilité 58,3 %.
- **Après :** **0 structure partielle**, 0 colonne non déclarée ; couverture technique 99,3 %, accessibilité 78,3 %.
- La mesure est faite sur le schéma réel par `php artisan data-extract:coverage`.
- Les instantanés de calcul relèvent de P1c-6 ; les fichiers des versions antérieures, de P1c-5.
- Le détail figure dans l'ADR-966.30.
