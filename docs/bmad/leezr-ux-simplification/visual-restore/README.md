# Retour arrière visuel (2026-11-27) — apparence d'avant ADR-911, fonctions de la vague 1 conservées

**Demande.** Corriger la régression visuelle, sans nouvelle proposition graphique. Les améliorations métier sont conservées.
Aucune migration, aucune écriture sur leezr.test, aucun push.

## 1. Méthode
- **Avant** : le code produit d'avant la refonte (`f9849122`, identique à `af59eb05` pour l'application). Il a été
  reconstruit dans un arbre séparé et servi sur 127.0.0.1:8887.
- **Après** : l'état de la vague 1 (`0bbfe098`), servi sur 127.0.0.1:8885.
- **Restauré** : l'état final de ce retour arrière, servi sur 127.0.0.1:8885.
- **Données** : les trois versions sont servies sur le **même** clone marqué (`leezr_audit_ux2`).
- **Captures** : mêmes comptes, mêmes adresses. Bureau 1440 px et téléphone 390 px, clair et sombre. Script :
  `scenarios/vr-capture.mjs`, en lecture seule.
- **Nom des captures** : `captures/<écran>-<variante>-<before|after|restored>.jpg`.

## 2. Travail non commité préservé (aucun reset, aucune suppression)
- **Vague 2** (U2, U3, U6, U7, U8), interrompue :
  - elle est rangée intacte sur la branche locale `wip/adr913-wave2` (commit `86b7a50f`) ;
  - elle n'est **pas** sur `dev`, donc ses changements de menu, de navigation basse et de Réglages ne sont plus visibles ;
  - elle sera reprise seulement sur votre GO.
- **Conservé sur `dev`** depuis cette branche : la correction « une prévisualisation ne lance pas la détection de
  présence » (correction de bug).
- **Fichiers non suivis qui ne sont pas les miens** (`DMS-ARCHITECTURE.md`, `.zip`) : laissés intacts.

## 3. Écrans restaurés
| Écran | Régression constatée (vague 1) | Restauration |
|---|---|---|
| Accueil Company | Bandeau d'accueil passé en pleine largeur. Nouvelle carte « À décider » avec un bouton Valider / Refuser par ligne. Carte « À surveiller » séparée. Bandeau orange de détection en tête de page | Mise en page d'origine : bandeau à 8 colonnes, carte compacte **« À traiter »** à 4 colonnes, même style de ligne (icône, libellé, nombre, chevron). Les décisions y apparaissent **par type**, lues dans la source unique. Chaque ligne ouvre « À décider » filtré. Le bandeau de détection retourne à sa place d'origine |
| Vue RH | « Centre de travail » remplacé par un bloc générique (gros boutons texte, carte étirée jusqu'en bas) | `_WorkCenter.vue` d'origine restauré tel quel (titre, sous-titre, filtres par type, icônes de validation), **alimenté par la source unique** : même total que le menu. Le bandeau de détection est revenu |
| À décider | Sous-titre long, sur deux lignes | Sous-titre court d'origine |
| Pré-paie (période) | Stepper à grandes icônes (la 5ᵉ étape sortait de l'écran). Actions d'en-tête cachées derrière ⋯. Un bouton coloré « Corriger » sur chacune des 56 lignes | Page d'origine restaurée (une page, actions d'en-tête). Sont conservés : le bandeau « à recalculer », la **correction par cause** affichée en lien texte discret (comme l'était « Exclure »), et « Exclure » en dernier derrière ⋯ |
| Absences | Rien de dégradé (un bouton « Absence » au lieu de deux) | Conservé. Bandeau de détection remis à sa place d'origine |
| Temps & pointages | Rien de dégradé (« Valider les feuilles prêtes » en tonal à côté de « Générer », comme « Exporter ») | Conservé |
| Menu latéral | « À décider » avec badge (composant Vuexy natif `badgeContent`) | Conservé. Les retraits de menu de la vague 2 ne sont plus sur `dev` |
| Collaborateurs, fiche, planning, espace salarié | Aucun changement visuel en vague 1 (la vague 2 est rangée) | Identiques à l'avant (vérifié sur les captures) |
| Platform | Aucun changement visuel | — |

## 4. Améliorations fonctionnelles conservées
- **Boîte « À décider »** : une seule source pour le badge, l'Accueil, la page et la Vue RH. Périmètre par permission
  effective, jamais sa propre demande.
- **Fuites de périmètre corrigées** : les compteurs de l'Accueil restent bornés au périmètre du lecteur.
- **Validation groupée des feuilles** : aperçu puis confirmation, mêmes règles et même audit, refus motivés feuille par
  feuille. L'aperçu ne lance plus la détection.
- **Pré-paie** :
  - protections R1.1 et GA-01 à GA-04 inchangées ;
  - « à recalculer » ;
  - correction proposée par cause ;
  - exclusion en dernier.
- **Corrections** :
  - le titulaire n'est jamais proposé comme remplaçant ;
  - liens profonds vers le pointage et le dossier ;
  - incident de présence sans clé brute, une ligne par pointage, motif proposé.
- **Traductions** : permissions en français, 26 clés brutes corrigées, langues sous leur nom natif, arabe non proposé.

## 5. Correctifs faits pendant la recette
- **Valeur périmée** : en navigation interne, l'Accueil affichait un compte « À décider » ancien. Il est désormais relu
  à chaque affichage.
- **Documents « à vérifier »** : ils comptent aussi l'état « en cours d'examen », comme l'onglet Documents.

## 6. Arbitrages restants (à votre décision)
- **Badge « 99+ »** : composant Vuexy natif, mais absent de l'ancien menu. À garder ou à retirer.
- **Accueil** : la phrase d'accueil dit « N décisions vous attendent. M autres éléments dans « À traiter ». ». L'ancienne
  phrase additionnait tout. À valider.
- **Composant `HomeDecisions.vue`** : il n'est plus utilisé. Je l'ai laissé sans le supprimer ; je le retire sur votre
  accord.
