# 11 — Décisions produit et validations juridiques requises

Type : **P** = produit · **J** = juridique (validation par un juriste / expert paie) · **P+J** = les deux.
Bloque = lot de la roadmap qui ne peut pas démarrer sans la décision.

| ID | Type | Question | Proposition par défaut (conservatrice) | Bloque |
|---|---|---|---|---|
| D01 | P | Catégories et coefficients : référentiel par convention (grille) ou saisie libre ? | grille issue de la convention confirmée, saisie libre seulement si aucune grille validée | C2 |
| D02 | P+J | Forfait jours / heures : plafond, jours de repos, suivi de charge à gérer dans Leezr ? | oui pour le plafond et les jours ; suivi de charge = entretien tracé (document) | C2, C4 |
| D03 | J | Temps partiel : bornes (24 h, 1/10, 1/3), majorations HC, convention applicable | supplétif légal tant qu'aucune convention validée | C4 |
| D04 | P+J | Quelles conventions couvrir d'abord ? (IDCC 0016 proposé) ; qui valide ? | 0016, revue par un juriste nommé ; aucune autre sans demande client | C7 |
| D05 | J | Personnel roulant : périmètre (marchandises, voyageurs, déménagement), temps de service, équivalences, décompte | à étudier sur textes ; d'ici là « régime roulant : règles non validées » affiché | C7 |
| D06 | J | Semaine coupée par un changement de régime : prorata du seuil HS ? | calcul par sous-période avec seuil proratisé, signalé | C4 |
| D07 | P | Établissement : notion légale (SIRET) distincte du site de travail ? Fériés locaux par lieu ? | oui, établissement rattaché au contrat ; site = lieu de travail | C2 |
| D08 | P | Intérimaires : gérés comme ressources planifiables sans paie ? | oui, hors paie, couverture comptée | C3 |
| D09 | J | Sortie : indemnité compensatrice de CP calculée par Leezr ? | non : variable transmise (jours restants) | C6 |
| D10 | J | Dérogations à 10 h / jour : par accord seulement, ou aussi demande à l'inspection ? | accord enregistré uniquement | C1 |
| D11 | P+J | Délai de prévenance des changements de planning (conventionnel) | avertissement si convention validée, sinon aucun | C1 |
| D12 | P | Interruption (sortie temporaire) : motifs, approbation, payée ou non | temps manquant à qualifier comme une absence partielle | C3 |
| D13 | P+J | Minutes avant / après l'horaire : comptées automatiquement ou à valider ? | à valider par le manager (G13), jamais d'arrondi défavorable | C3, C4 |
| D14 | P | Qualifications d'un retard / départ : catalogue (absence partielle typée, justifié payé, justifié non payé, injustifié) | absence partielle typée par défaut, « justifié payé » sur décision | C3 |
| D15 | J | Maladie : lien départ anticipé → arrêt ; carence hors Leezr | absences liées, aucune indemnité calculée | C3 |
| D16 | P | Absence injustifiée : variable seulement (pas de retenue calculée) — confirmer | confirmé (P0) | — |
| D17 | P+J | Absence prolongée sans nouvelles : regroupement et procédure suggérée | regroupement + information, aucune procédure automatique | C3 |
| D18 | J | Jours fériés autres que le 1er mai : chômés / payés / majorés selon convention et ancienneté | aucune valorisation tant que non validé ; mesure seule (P1) | C4 |
| D19 | J | Types d'absence légaux (événements familiaux, AT/MP, maternité / paternité…) : durées par Market | catalogue Platform validé ; aucune durée sans source | C5 |
| D20 | J | Congés : ouvrables / ouvrés, période de référence, acquisition maladie, fractionnement, fériés pendant les congés | droit commun à valider ; affichage du mode de décompte | C5 |
| D21 | J | Reports / plafonds de congés (fiche `../41`) | aucun report automatique avant décision | C5 |
| D22 | P | Périodes bloquées pour les congés | configuration Company, refus motivé | C5 |
| D23 | J | RTT : acquisition selon accord | uniquement si un accord est déposé | C5 |
| D24 | J | Barème HS supplétif FR (L3121-36) validé ? semaine de décompte par défaut (L3121-35) | à valider puis activer | C4 |
| D25 | P+J | Accords d'entreprise : qui les dépose, quel contrôle (texte, dépôt), quelles règles activables | RH dépose le document ; Leezr n'active que les thèmes permis | C1 |
| D26 | J | Contingent et COR (seuil d'effectif, calcul) | supplétif à valider ; compteur informatif tant que non validé | C4 |
| D27 | P+J | Repos compensateur de remplacement / récupération : conditions | uniquement avec accord ou décision documentée | C4 |
| D28 | J | Assimilations (CP, fériés chômés, absences) dans le décompte HS | travail effectif seul, sauf accord | C4 |
| D29 | P+J | HS non demandées : acceptation / refus tracé, effets | heures accomplies affichées ; décision tracée ; aucune suppression | C4 |
| D30 | J | Aménagement pluri-hebdomadaire : accord requis, période | uniquement avec accord déposé | C4 |
| D31 | J | Nuit : plage, statut de travailleur de nuit, contreparties | supplétif à valider ; statut informatif | C4 |
| D32 | J | Dimanche : dérogations applicables à la logistique / au transport | à étudier ; signalement seulement | C4, C7 |
| D33 | J | Cumul des majorations (nuit + HS + férié) | selon convention ; aucun cumul calculé sans règle | C4 |
| D34 | P | Absences collectives (pont, fermeture) | type « absence collective » avec choix décompte / récupération | C5 |
| D35 | P | Régularisations après clôture : automatiques sur la période suivante ? | proposées, validées par la RH | C6 |
| D36 | J | Changement de convention : transition, maintien des avantages | date d'effet + note, pas de calcul de maintien | C1 |
| D37 | P | Catalogue de variables de paie et correspondances par logiciel | catalogue Leezr + correspondances par connecteur | C6 |
| D38 | P | Estimations de coût (sureffectif, HS) : afficher ? | oui, marquées « estimation » | C6 |
| D39 | P | Revue juridique : rôle Platform dédié, preuve conservée | rôle `legal_reviewer` Platform | C1 |
| D40 | P | Recours du salarié sur une décision | demande de révision tracée | C3 |
| D41 | P | Pointage hors ligne | file locale horodatée, marquée « hors ligne » | C3 |
| D42 | P | Validation journalière en lot par le manager | oui pour les journées sans écart | C3 |
| D43 | P | Délégation temporaire de validation | suppléant daté | C3 |
| D44 | P | Nouvelles permissions (`rules.agreements_manage`, `payroll.period_close`) | à intégrer au catalogue RBAC | C1, C6 |
| D45 | P | Date de bascule du nouveau décompte HS par Company / période | après simulation comparée validée par la RH | C4 |
| D46 | P+J | Qui fixe le **mode d'articulation** d'une règle pour un Market (doc 13 §2) ? | Platform, avec la revue juridique de la version | CU, C1 |
| D47 | P | Market par défaut quand une donnée manque (aujourd'hui repli implicite `'FR'`) | **aucun** repli : erreur explicite et donnée à compléter | CU |
| D48 | P | Gouvernance des extensions métier (qui les active, versionnement, tests de contrat) | module activé par la Company, suggéré par le JobDomain, tests de contrat obligatoires | C4, C7 |
| D49 | P+J | Royaume-Uni : constituer les règles (sources, revue) ou rester « non configuré » | rester « non configuré » jusqu'à une demande client | — |
| D50 | P | Créer les JobDomains Restauration et Coiffure (presets) avant ou après C1 | après C1 (presets fondés sur les régimes et stratégies) | C1 |
