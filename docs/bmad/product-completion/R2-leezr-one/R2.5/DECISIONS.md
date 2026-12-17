# R2.5 — Décisions (ChatGPT, 2026-12-17) — DÉFINITIVES

- Source : ChatGPT (pilote produit), relayé par le coordinateur le 2026-12-17. **GO IMPLÉMENTATION**, décisions Q1 → Q7 **définitives**.
- Cadrage : `FRAMING.md` (commit `98b4554f`), questions Q1 → Q7 du §8.
- Règle de continuité : tout nouvel arbitrage est ajouté ici, daté. L'historique de conversation ne fait pas foi.
- Contraintes rappelées : endpoints existants seulement (backend additif et testé si besoin — aucun changement backend dans ce lot) ;
  prix revérifié côté serveur à l'envoi (`quote_hash`), 409 → nouveau consentement ; un écran = une action principale ; FR/EN, AR sur le repli EN.

| # | Décision (définitive) | Application dans cette branche |
|---|---|---|
| Q1 | Aucune case de consentement, aucun texte juridique inventé. Un emplacement isolé est réservé pour R1. | `_RegisterStepSummary.vue` : `<slot name="consent" />` vide entre les réassurances et l'action principale. Aucun champ `terms_accepted` envoyé. |
| Q2 | Contenu actuel de `GET /public/plans` conservé (noms, prix serveur) ; le contenu d'offre change en R3. | Cartes de formule = `plans` du serveur ; montant `price_monthly` / `price_yearly` formaté par `Intl` dans la devise de la plateforme ; aucun prix de maquette (29/79/149 €). |
| Q3 | Le champ « Votre équipe » est supprimé. | Le bloc taille d'équipe + besoins (`_RegisterStepNeeds.vue`, recommandation MF-3B côté client, jamais envoyée au serveur) n'est plus affiché ; l'état `needsSize`/`needsChosen` et la recommandation sont retirés. Les options cochées restent conservées d'une formule à l'autre. Dans `mf3b-commercial-recipe`, les trois parcours de recommandation sont remplacés par un test d'**absence** (ni question de taille, ni recommandation), commenté Q3. |
| Q4 | Statut par ligne seulement ; pas de total « 38 réglages ». | `preparedRows()` : une ligne par famille réellement présente (postes, absences, temps de travail, modèles), statut dérivé de `preview` ; « n à relire » = `preview.to_verify`. Rail : « Préparé » + familles, jamais de total. |
| Q5 | Code NAF affiché ; libellé seulement si l'API le renvoie. | `railFacts().naf` = `{ code: lookup.activity_code, label: lookup.activity_label ?? null }` ; `POST /register/lookup` ne renvoie pas de libellé aujourd'hui → code seul. |
| Q6 | Aucun badge de réassurance qui ne soit vérifiable dans le code ou la configuration. | Gardés : « Paiement sécurisé » (carte saisie dans Stripe Elements, jamais par le serveur Leezr) quand un paiement est requis ; « Essai gratuit » seulement si `plan.trial_days > 0`. Retirés : « Données hébergées en France », « RGPD », « Sans engagement » (non démontrables dans le code). |
| Q7 | **Révisée (définitive)** : si l'échec de l'aperçu empêche de garantir la configuration, le prix ou le consentement → **progression bloquée + Réessayer**. Un échec purement informatif laisse continuer. | `previewFailureMode({ failed, conventionId })` : convention en jeu (proposée ou choisie : confirmation, dispositions, options nécessaires et leur prix) → `blocking` : « Continuer » désactivé, bouton « Réessayer ». Sans convention (règles nationales seules, l'aperçu est descriptif) → `informative` : avis discret, « Continuer » disponible ; la création revérifie tout côté serveur. Tests : unité `previewFailureMode` + e2e « Q7 blocking » et « Q7 informative ». |

## Autres choix d'implémentation

- **Quote drift** : `POST /register` en 409 (`code: quote_changed`) **ou** 422 sur `quote_hash` (comportement serveur actuel, MF-3A) → estimation recalculée, nouveau total affiché (`r25-quote-changed`), envoi désactivé jusqu'à la case « J'accepte ce nouveau montant ». Aucun changement serveur.
- **Langue** : une langue déjà choisie (cookie de langue de l'application) n'est plus écrasée par le navigateur ni par le marché ; sinon navigateur (fr / ar / en) puis marché, comme avant. L'arabe n'a pas de namespace `register` : repli EN, `dir=rtl`.
- **Ouverture directe d'une étape de base** (`/register?step=prepared|account|summary`) : rien n'est sauté côté serveur (création revérifiée, champ refusé → retour à son étape).
- **Libellé du bouton** : « Continuer » (maquette) au lieu de « Suivant » ; les specs historiques d'inscription qui cherchent « Suivant » sont mises à jour.
- Étiquette « Correspond le mieux » : seulement pour une convention déclarée par un établissement (`lookup.establishments`), jamais le classement serveur seul.

## Écarts assumés par rapport aux maquettes

- Pas de case CGU ni de liens juridiques (Q1, R1).
- Pas de « Votre équipe » (Q3), pas de « 38 réglages » (Q4), pas de libellé NAF (Q5), pas de « Données hébergées en France » / « Sans engagement » (Q6).
- Aucun contenu de maquette (« Transports Morel », SIRET 853…, 29/79/149 €, 94,80 €, « Nicolas Morel »).
- Le champ SIRET n'est marqué « facultatif » que si le champ `siret` du marché ne l'exige pas (en France il est requis par la configuration).
