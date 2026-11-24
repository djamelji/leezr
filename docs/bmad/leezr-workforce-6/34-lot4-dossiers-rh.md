# Workforce 6.0 · 34 — Lot 4 : dossiers RH, contrats, avenants, documents

> 2026-11-23 · ADR-894 · local, non poussé, non déployé. Base : lot 3.1 (`ff2e8a53`). Écritures de recette sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr.test` en consultation.

## 1. Audit ciblé

| Parcours | Constat |
|---|---|
| Fiche collaborateur | **Une seule fiche existe déjà** (ADR-753/768) : 5 onglets (vue d'ensemble, informations & emploi, documents & contrats, temps & absences, accès). Rien à recréer : à consolider. |
| Contrat | Carte « contrat en cours » puis une carte « Avenants » dont le tableau « Situation contractuelle » **répétait** les valeurs du contrat quand il n'y a aucun avenant. Un premier contrat en **brouillon** était titré « Contrat en cours » et **ne pouvait pas être activé** depuis la carte (l'action n'existait que dans la liste des autres contrats). Le tiroir de création de contrat était un `VNavigationDrawer` brut (hors convention ADR-890). |
| Registre | Liste complète (états, échéances) mais **pas de fiche contrat** : chaque ligne quittait le registre pour la fiche personne. |
| Avenants | Moteur complet (ADR-867/885 : dates d'effet sans réécriture, verrou de version, droits rémunération, document, signature). Écarts UX : un sélecteur de « type » sans **avant / après** ; l'**ordre** document → signature n'était pas dit (soumettre d'abord faisait disparaître la signature électronique) ; après la signature du collaborateur, l'avenant restait « en attente du collaborateur ». |
| **Signature → avenant (défaut bloquant)** | Une demande de signature d'avenant compte **deux signataires** (collaborateur puis représentant de l'employeur). Une fois la demande **complétée**, rien ne faisait avancer l'avenant : il restait « à signer » tant que les RH ne recliquaient pas « Enregistrer la signature ». |
| Documents RH | 7 blocs empilés (pièces demandées, documents générés, signatures, bulletins), certains vides ; « Contrat de travail » listé « à fournir » alors qu'un contrat généré existe (type de pièce configuré par la société — conservé, voir risques). |
| Informations & emploi | Données sans source canonique claire : « Intitulé de poste » (texte libre) à côté du **poste** RH ; « Planning horaire » / « Mode de travail » (champs de la société) à côté du **modèle de travail** du contrat ; le sélecteur « Rôle » (un accès) parmi les informations personnelles. Ce sont des champs configurés par la société / le métier : **décision à prendre**, non modifiés. |
| Dates | Les dates seules (`2026-12-01`) étaient lues comme un instant UTC (veille affichée à l'ouest de UTC). |
| Messages | Refus de contrat en anglais brut (« Contract period overlaps… »). |
| Superposition | Un tiroir ouvert depuis un autre tiroir s'affichait dessous (actions inaccessibles). |

## 2. Plan court

1. **Fiche contrat** depuis le registre, sans le quitter : un tiroir qui réutilise `EmployeeContract` et `EmployeeAmendments` (aucun second éditeur).
2. **Avenant guidé** : dispositions modifiées (une ou plusieurs → « mixte »), **avant / après à la date d'effet** (situation du serveur), date ≥ aujourd'hui, « Étape suivante » en clair et bouton principal sur l'action suivante.
3. **Signature → avenant** : une demande complétée enregistre l'avenant signé par son propre service (mêmes contrôles) ; l'état réel des signataires est exposé (« en attente de l'employeur »).
4. **Contrat** : brouillon = « Contrat en préparation » avec Activer / Abandonner ; tiroir Leezr ; refus traduits ; tableau de situation seulement s'il existe des avenants.
5. **Documents** : une zone, des filtres (Tous · Demandés à la personne · Contrats & avenants · Signatures) sur les sources existantes.
6. **Tiroirs empilables** (AppDrawer) : un tiroir seul garde la superposition de Vuetify ; un tiroir ouvert par-dessus un autre passe juste au-dessus du plus haut ouvert (une première version à valeur fixe passait sous les menus puis sous le voile du planning : corrigée).

## 3. Wireframes

### Registre → fiche contrat (tiroir)
```
Contrats de travail                                      [Modèles de contrat]
┌ Actifs 38 │ Brouillons 2 │ Fins 60 j 0 │ Avenants en cours 0 │ Essais 0 ┐
[Tous 40][Actif 38][Brouillon 2]…                    [🔍 nom]
│ BD Bob Dupont │ CDI 35 h │ 1 oct. 2025 → sans terme │ — │ Actif │ › ── clic ──►  ┌ Contrat · Bob Dupont ───────────── ✕ ┐
                                                                                   │                  Ouvrir la fiche → │
                                                                                   │ ▣ Contrat en cours        Actif    │
                                                                                   │ CDI · Horaire 35 h · 01/10/2025    │
                                                                                   │ Rémunération 2 200 € / mois        │
                                                                                   │ Avenants              [+ Nouvel]   │
                                                                                   │ Situation au [date] (si avenants)  │
                                                                                   │ ● Durée du travail  Signé  03/12   │
                                                                                   │   35 h → 30 h  Brouillon›À signer› │
                                                                                   │   Signé›En vigueur                 │
                                                                                   │   → Signé : s'appliquera le 03/12  │
                                                                                   │   [Voir le document] [Annuler]     │
                                                                                   │ ● Contrat principal depuis 01/10   │
                                                                                   └────────────────────────────────────┘
```
### Nouvel avenant (tiroir empilé)
```
Dispositions modifiées  [✓ Durée du travail] [Rémunération] [Poste] [Dates]
Date d'effet [03/12/2026]  (≥ aujourd'hui)
Durée hebdomadaire [30]    Modèle de travail [▾]
┌ Disposition         │ Avant (au 03/12/2026) │ Après ┐
│ Durée hebdomadaire  │ 35 h                  │ 30 h  │
│ Modèle de travail   │ Horaire               │ —     │
Motif [……]                                   [Annuler] [Créer le brouillon]
```
### Fiche collaborateur › Documents & contrats
```
Contrat  (carte : en cours / en préparation [Activer] [Abandonner])
Avenants (vie du contrat, étapes, étape suivante, documents, signatures)
Documents  [Tous] [Demandés à la personne] [Contrats & avenants] [Signatures]
  … sections existantes affichées selon le filtre …
Bulletins de paie
```
### Collaborateur (téléphone)
```
Mon espace › Signatures      [Tous] [À signer]
Avenant au contrat — à signer avant le 23 déc.       [Signer]
→ page de signature : document, consentement, Signer → « Document signé »
```

## 4. Composants réutilisés

`EmployeeContract`, `EmployeeAmendments`, `AppDrawer` (ADR-782/890), `AppStatusChip`, `AppStatStrip` (registre, inchangé), `VChipGroup`, `VTimeline`, `MemberDocumentsWorkflowPanel`, `EmployeeDocumentsSection`, `EmployeeSignaturesSection`, `PersonPayslips`, `MySignatures`, page `/sign/{token}`, `AmendmentService` (create / document / request-signature / recordSignature / apply), `FinalizeSignatureRequestUseCase`, `CreateContractUseCase`, `ActivateContractUseCase`. **Créé** : `contracts/_ContractSheet.vue` (assemblage des deux composants existants dans un tiroir).

## 5. Recette (clone, navigateur Europe/Paris)

| Parcours | Résultat |
|---|---|
| Contrat | brouillon créé (201) pour une personne sans contrat → « Contrat en préparation » + Activer → **Actif** (200) |
| Unicité / chevauchement | second contrat sur une période ouverte → **refusé** (422) avec un message français lisible |
| Avenant | registre → fiche contrat → Nouvel avenant (tiroir au-dessus) → **35 h → 30 h** au 03/12/2026 → brouillon (201) ; un 2ᵉ avenant sur la même disposition est **refusé** tant que le 1ᵉʳ est en cours ; annulation motivée (200) |
| Document | « Étape suivante : générer le document » → document généré (200), « Voir le document » |
| Signature | « Signature électronique » (200) → Bob, téléphone : Mon espace › Signatures → page de signature → **Document signé** → l'avenant affiche « le collaborateur a signé : en attente de l'employeur » → le responsable signe dans « Mes signatures » → **l'avenant passe « Signé — s'appliquera le 03/12/2026 »** sans autre clic |
| Historique | vie du contrat : avenant signé, avenant annulé (motif), contrat principal ; documents générés : version signée téléchargeable ; signatures : « Terminée · 2 signataires » |
| Droits réduits | manager (consultation) : aucun « Nouvel avenant », aucune annulation, aucun ajout de contrat ; avenant forcé par l'API → **403** |
| Autre société | `GET …/amendments` avec la société 2 → **403** |
| Thèmes / formats | fiche Documents & contrats : ordinateur clair / sombre, tablette, téléphone clair / sombre ; registre sombre ; 0 erreur console |

**Tests** : PHP complet 5 032 réussis, 0 échec, 13 ignorés (après la dernière modification serveur) ; `Adr885…::test_a_completed_electronic_signature_signs_the_amendment_by_itself` (collaborateur puis employeur signent → avenant signé seul, contrat non réécrit, plus de retour arrière) ; contrats 148/148. E2E (clone) : nouveau `workforce-lot4-contracts.spec.js` 2/2 ; campagne large 33 réussis / 4 échecs / 1 ignoré, dont 2 rejoués verts hors veille (`ux4 › responsable`, `lot3 › nuit` : délais dépassés pendant une mise en veille de la machine) et **2 antérieurs au lot 4** (`m7-lot2-people › compte…`, `m7-lot4-recette › interactions mobiles` : case du tiroir « Ajouter une personne » hors écran ; reproduit sans les changements du lot 4, tiroir non modifié depuis le 22/11). Build vert.

Captures : `captures/lot4/before` et `captures/lot4/after`.

## 6. Risques résiduels

1. Champs de la société en doublon d'une donnée canonique (« Intitulé de poste », « Mode de travail », « Planning horaire ») et « Rôle » parmi les informations personnelles : décision métier / configuration du métier à prendre ; aucun champ supprimé.
2. « Contrat de travail » reste une pièce demandable (cas d'un contrat signé hors Leezr) même quand un contrat est généré.
3. La propagation signature → avenant enregistre la signature au nom du système (pas d'utilisateur) ; si le serveur la refuse (situation changée entre-temps), l'avenant reste « à signer » et le motif est journalisé (`amendment.signature_propagation_refused`).
4. La section Bulletins est chargée à l'apparition (`VLazy`) : elle paraît vide sur une capture pleine page.
5. Les autres tiroirs bruts des écrans Personnes (`PersonAddDrawer`, `PersonPreview`, import) n'ont pas été convertis (hors parcours contrat).
