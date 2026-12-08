# ADR-950 — Activation d'une nouvelle Company : parcours réel mesuré (2026-12-08)

> Audit seulement, aucune implémentation. Méthode convenue avec ChatGPT (consultant) : parcours rejoué jusqu'à des
> actions **réellement enregistrées**, sur un clone isolé marqué `leezr_recipe_activation950` (copie de la base locale,
> migrée, servie par `scripts/audit842-serve.sh` sur 127.0.0.1:8950, build `e21317a9`). Société de test « Recette
> Activation Transport », métier Logistique, offre Starter + option Ressources humaines. Aucune écriture sur DEV ni PROD.

## 1. Mesures

| Parcours | Écrans | Actions (clics + saisies) | Résultat |
|---|---|---|---|
| Inscription → accueil | 6 (secteur, entreprise, convention, configuration, compte, récapitulatif) | ≈ 20 (dont 6 saisies) | Compte et société créés, arrivée sur l'accueil « 67 % mise en service » |
| Premier collaborateur (sans compte) | 1 tiroir | 6 | Enregistré, fiche ouverte avec « Intégration 1/3 » |
| Premier créneau de planning | 6 (Fonctionnalités, achat, assistant, planning, fiche › contrats, planning) | ≈ 30 | Enregistré **au 2e essai** (refus « contrat actif » au 1er) |
| Première demande de document | 1 dialogue | 4 | Enregistrée **mais adressée à la mauvaise personne** |

## 2. Constats prouvés (classés par gravité)

### P0 — bloquent la première valeur ou produisent un résultat faux
1. **Demande de document mal adressée.** Documents › « Demander un document », périmètre « Tous » : la demande de permis de conduire est créée pour la propriétaire (seul compte), pas pour le chauffeur sans compte. Message « 1 demande(s) créée(s), 0 ignorée(s) » : le salarié sans compte n'est ni servi ni signalé.
2. **Planning bloqué sans chemin.** Créer un créneau échoue (« Le salarié doit avoir un contrat actif », invariant I4 de `CreateShiftUseCase`) ; le formulaire proposait pourtant le salarié, et le message n'offre aucun lien. Le bouton « Contrat de travail · Faire » de la fiche ouvre la **génération** (module Contrats inactif → toast brut en anglais « Module 'workforce_contract' is not active for this company. », et « aucun modèle publié » alors que l'inscription annonçait 2 modèles). La simple saisie du contrat existe (fiche › Documents & contrats › « Ajouter un contrat »), crée un **brouillon** qu'il faut encore « Activer ».
3. **Annuaire officiel désactivé partout.** `CONVENTIONS_REGISTRY_ENABLED` absent en local, DEV et PROD : la recherche SIRET répond toujours « annuaire non consultable » ; tout est saisi à la main (l'API publique répond, 0,3 s).

### P1 — friction ou confusion forte
4. **SIRET saisi deux fois** (encadré de recherche puis champ obligatoire, non recopié).
5. **Convention hors sujet proposée** : « Coopératives agricoles laitières (IDCC 7004) » à une entreprise de logistique, au même rang que Transports routiers.
6. **Options gratuites indispensables non cochées** : « Ressources humaines » (0 €), nécessaire pour gérer des collaborateurs, et « Contrats de travail » (0 €) ne sont pas présélectionnées ; le Planning (29 €) n'apparaît pas dans le menu tant qu'il n'est pas acheté, sans invitation à le découvrir.
7. **Achat sans moyen de paiement** : activer Planning sur une offre gratuite crée une facture « open » de 34,80 € et active le module immédiatement, sans demander de carte — risque d'impayé et de suspension surprise.
8. **Clés techniques affichées** sur la fiche (Cadre de travail) : « annual_leave : non vérifiable », « classification.prestations_logistiques… » ; 4 « À préciser » de jargon conventionnel (personnel, travail de nuit, sous-secteur, territoire).
9. **Préconfiguration métier incomplète** : assistant Planning « Aucune proposition disponible pour votre activité » ; pièces du métier (permis…) « Optionnel » tant que le poste n'est pas défini ; l'accueil dit « Aucun document requis configuré » alors que l'inscription annonçait « 5 documents demandés ».

### P2 — finitions
10. Description du secteur en anglais (« Transport, fleet management, dispatch ») ; logo superposé au titre du panneau d'inscription.
11. Secteur unique à cliquer quand il n'y en a qu'un ; employé unique et date non présélectionnés dans « Nouveau créneau ».
12. Option nommée « Ressources humaines » puis « RH & Effectifs » au récapitulatif ; la convention choisie n'y figure pas.
13. Inclus présentés au dirigeant : « Thème », « Modules », « Journal d'audit » (vocabulaire technique) ; assistant « Trois étapes » qui en affiche deux.
14. « Compléter le profil de l'entreprise » coché alors que seuls nom + SIRET sont saisis ; deux jauges de progression sur l'accueil (67 % et 4/6).
15. Progression de l'inscription perdue si l'onglet est fermé.

### Points forts observés
Inscription sans configuration technique ; arrivée directe sur l'accueil avec actions utiles ; ajout d'un collaborateur sans compte en 6 actions ; contrat prérempli (CDI, horaire, 35 h, date du jour) ; fenêtre d'achat claire (HT, TVA, TTC, conséquences) ; créneau en brouillon puis publication de la semaine.

## 3. Propositions (format convenu : problème · bénéfice · simplification · impact offre · coût/risque)

| # | Proposition | Problème Company | Bénéfice produit / commercial | Impact modules / plans | Coût · risque |
|---|---|---|---|---|---|
| A | Demande de document : servir aussi les salariés sans compte (lien/dossier existant ADR-772/796) et dire qui est ignoré | La demande part à la mauvaise personne | Conformité documentaire réelle dès J1 (argument de vente n°1 du transport) | Aucun | Moyen · faible (moteurs existants) |
| B | « Contrat de travail · Faire » ouvre la **saisie** du contrat (pas la génération) ; brouillon activable en un geste ; le refus du planning propose « Ajouter le contrat » | Premier planning impossible sans détour | Temps jusqu'au premier planning divisé par ~3 | Génération reste dans le module Contrats | Faible · faible |
| C | Activer l'annuaire officiel (flag) + recopier le SIRET recherché | Saisie manuelle intégrale | Inscription plus courte, données justes, convention suggérée | Aucun | Très faible · **décision propriétaire** (appel API externe en PROD) |
| D | Présélectionner les options **gratuites** nécessaires au métier (RH, Contrats) ; montrer les options payantes dans le menu en « à découvrir » | Modules indispensables oubliés, upsell invisible | Activation complète + découverte du premium | Touche l'ADR-918 « jamais précoché » (pensé pour le payant) → **décision propriétaire** | Faible · moyen |
| E | Achat d'option sur offre gratuite : demander le moyen de paiement (ou essai) avant activation | Facture ouverte sans carte | Pas d'impayé ni de suspension surprise | Billing | Moyen · moyen |
| F | Traduire / masquer les clés techniques du Cadre de travail ; ne proposer que les conventions pertinentes au métier en tête | Jargon, confiance entamée | Produit « carré » perçu | Aucun | Faible · faible |
| G | Finitions P2 (i18n secteur, présélections, libellés, progression unique) | Petites frictions cumulées | Image professionnelle | Aucun | Faible · nul |

Ordre recommandé : **A, B** (valeur immédiate, faible risque), puis **F, G**, puis **C, D, E** (décisions du propriétaire).
