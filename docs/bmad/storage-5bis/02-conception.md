# Lot 5 bis — Proposition de conception : stockage canonique (2026-12-11)

## Principe

**Un registre des fichiers physiques**, et non une somme des tables métier.

- Chaque fichier physique d'une entreprise correspond à **une ligne**, `stored_files`, identifiée de façon unique par son disque et son chemin. Plusieurs tables métier peuvent référencer le même fichier : il n'est compté qu'une fois, ce qui supprime les doubles comptages relevés dans l'inventaire.
- La consommation est un **compteur par entreprise**, `company_storage_usage`, mis à jour dans la même transaction que le registre.
- Ce compteur garde une répartition par catégorie. Aucun balayage du disque n'a lieu pendant une requête.

## Modèle (migrations additives)

**`stored_files`**

| Colonne | Contenu |
|---|---|
| `id` | identifiant |
| `company_id` | entreprise ; null pour la Platform |
| `disk`, `path` | emplacement, unique ensemble |
| `size_bytes`, `sha256` | taille et empreinte |
| `category` | `documents`, `document_versions`, `generated`, `signed`, `payroll`, `dsn`, `workforce_pieces`, `exports`, `onboarding` |
| `mandatory` | booléen |
| `temporary` | booléen |
| `created_at`, `released_at` | création et libération |

**`company_storage_usage`**

| Colonne | Contenu |
|---|---|
| `company_id` | clé primaire |
| `used_bytes` | octets comptés |
| `by_category` | répartition, en JSON |
| `updated_at` | dernière mise à jour |

## Service central `TenantStorage`

Il remplace l'appel direct à `Storage::disk()->put*` chez les producteurs. L'ordre des opérations est le suivant :

1. **Verrou** sur la ligne `company_storage_usage`. Les dépôts concurrents d'une même entreprise sont ainsi sérialisés, selon la règle de l'ADR-962.97 : aucune lecture simple avant le verrou.
2. **Contrôle** de la taille **finale**, c'est-à-dire après traitement.
3. **Écriture** du fichier.
4. **Enregistrement** et incrément, dans une seule transaction. En cas d'échec, le fichier écrit est supprimé.

Opérations :
- **Remplacement** : le nouveau fichier est enregistré. L'ancien est libéré, ou passe en `document_versions` si la version est conservée : il **reste compté**.
- **Suppression** : `release`. Les octets ne sont décomptés qu'une fois le fichier réellement supprimé.

## Règles de quota

- **Bloquants** : les dépôts des utilisateurs (U).
- **Comptés mais jamais bloqués** : les fichiers produits par le système (S), comme les bulletins officiels, contrats, DSN, documents de sortie, documents signés. Un document réglementaire n'est jamais refusé faute de place.
- **Documents obligatoires** : comptés, et exemptés de blocage quand leur remise est due. L'exemption est **déterminée par le serveur**, à partir du type demandé par l'employeur, d'une pièce de procédure ou d'un document légalement dû. Le navigateur ne peut jamais la demander.
- **Temporaires** (exports, quarantaine, fichiers de préparation) : enregistrés pour le suivi et les fichiers orphelins, mais **hors quota**, car purgés par rétention.
- **Hors entreprise** (Platform, avatars globaux) : hors quota. Ils sont mesurés dans la capacité globale.
- La sémantique commerciale des plans (Go) ne change pas. Elle est simplement appliquée à tout ce qui est réellement stocké.

## Réconciliation `storage:reconcile`

- **Par défaut** : prévisualisation, sans aucune écriture.
- **Écarts détectés** :
  - fichiers enregistrés mais absents ;
  - fichiers présents mais non enregistrés (orphelins), par entreprise quand le chemin le permet ;
  - références multiples ;
  - écarts de taille ;
  - fichiers temporaires périmés ;
  - écart du compteur.
- **`--apply`** reconstruit le registre et le compteur de façon **idempotente** (remplissage initial). Elle **ne supprime aucun fichier**.

## Interfaces (presets existants)

- **Company** : quota inclus, consommation, espace disponible, dépassement, répartition par catégorie.
- **Platform** : consommation par entreprise, quota, dépassement, capacité globale, anomalies de réconciliation. **Aucun contenu de document** n'est transmis : métadonnées seulement. Ce volet est rattaché à l'ADR-962.87 (fiche Company Platform).

## Découpage proposé

| Lot | Contenu |
|---|---|
| **5bis-1** | Registre, compteur, `TenantStorage` sur les producteurs utilisateur (#1 à #4, #18 à #21), contrôle de la taille finale, correction du #3, exemption serveur des documents obligatoires, réconciliation en prévisualisation et remplissage, tests et recette MySQL des dépôts concurrents |
| **5bis-2** | Producteurs système (#5 à #17, #22), comptés sans blocage ; fichiers orphelins certains corrigés sans suppression automatique : DSN régénérée, ligne de coffre d'un document généré supprimé, nouveaux chemins avec préfixe d'entreprise |
| **5bis-3** | Interfaces Company et Platform |

## Points à arbitrer

1. **Versions de documents** : comptées. Elles sont physiquement présentes, et c'est le comportement attendu d'un coffre.
2. **Exports** : hors quota, car temporaires et purgés.
3. **Documents système obligatoires** : comptés mais jamais bloquants. Une entreprise peut donc dépasser son quota par la seule production réglementaire : c'est alors un dépassement affiché, jamais un refus.
4. **Pas de stockage d'objets (S3)** dans ce lot : le registre est indépendant du disque.
