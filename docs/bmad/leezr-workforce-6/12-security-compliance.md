# Workforce 6.0 · 12 — Sécurité et conformité

## 1. Modèle de menace (résumé)

| Actif | Menace | Parade principale |
|---|---|---|
| Données RH de la Company A | Lecture par la Company B, ou par une intégration de B | Company **déduite de l'identité** ; `CompanyScope` + mode strict hors HTTP (P0-D) ; tests d'isolation par ressource API |
| Données sensibles (santé, NIR, IBAN, rémunération) | Exposition par une intégration trop large | Classification par champ ; scopes sensibles **fermés par défaut** ; journal de chaque lecture |
| Réseau interne du VPS | SSRF par webhook, SFTP ou appel REST configurés par une Company | Validation de destination (§3) ; IP fixée ; aucune redirection |
| Secrets des connexions | Fuite par journal, export ou interface | Chiffrement dédié, masquage, jamais renvoyés, rotation |
| Intégrité des données | Synchronisation qui écrase, boucle ou propage des suppressions | Maître par donnée, empreintes, conflits, garde-fous de volume, anti-boucle, aucune suppression propagée |
| Disponibilité | Rafale d'API, boucle de webhooks | Limites par identité et par Company, file dédiée, coupe-circuit par connexion |
| Comptes | Identité machine utilisée comme porte dérobée | Pas de droit Platform ; intersection des droits avec ceux de l'administrateur créateur ; expiration ; révocation |

## 2. Contrôles par domaine

| Domaine | Exigence | Statut actuel | Lot |
|---|---|---|---|
| Isolation multi-tenant | Chaque ressource API filtrée par la Company de l'identité ; test « autre Company → 404 » pour chaque route | `CompanyScope` existant | 5 |
| Authentification des connecteurs | OAuth 2.0 ou clé ; jamais un mot de passe utilisateur | — | 5, 6 |
| Secrets | Chiffrement au repos ; clé dédiée ; rotation ; masquage | Partiel (secrets Stripe et signature en `.env`) | 6 |
| Scopes minimaux | Lecture et écriture séparées ; pas de joker | — | 5 |
| Révocation | Effective en moins de 60 s ; jetons et sessions OAuth détruits | — | 5 |
| Base légale RGPD | Registre : finalité de chaque connexion (exécution du contrat de travail, obligation légale) ; information des salariés | — | 6 (modèle de texte) |
| Sous-traitance | DPA avec chaque fournisseur (connecteur, IA, SMS, LRE) ; localisation affichée | — | Par lot partenaire |
| Journalisation | Accès API, lectures sensibles, changements de connexion, résolutions de conflit | Audit existant | 5, 6 |
| Masquage | Journaux sans corps ni données personnelles ; supervision Platform en compteurs | — | 6 |
| Webhooks signés | HMAC SHA-256 horodaté, tolérance de 5 min, double secret pendant la rotation | Signature externe : oui (ADR-765) ; automatisations : **non** | 6 |
| Validation des entrants | Signature, schéma, déduplication, antivirus pour les fichiers | Billing et Signature : oui | 6 |
| Limites de débit, quotas | Par identité, par Company, par plan ; 429 | Limiteurs par route (ADR-830) | 5 |
| Reprises | Backoff exponentiel, plafond, file des rejets | Billing : oui | 6 |
| Réconciliation | Rapport des écarts par connexion | — | 6 |
| Conservation | Journaux API 90 j ; `sync_items` 180 j ; preuves d'envoi selon le marché | Markets | 6 |
| Portabilité | Export complet de la Company inclut les connexions (sans secrets) et les identifiants externes | Export de fin de relation (ADR-845) | 6 |
| Accès des prestataires | Rôle `payroll_provider` limité aux périodes transmises ; expiration | — | 9 |
| Supervision des erreurs | Tableau Platform agrégé ; alerte Company | — | 6 |

## 3. Constat à traiter en priorité (avant tout nouveau webhook)

**Action `webhook` des automatisations Company** (`app/Core/Automation/ActionExecutor.php`, `executeWebhook`) :

- l'URL n'est validée que par `FILTER_VALIDATE_URL` : pas de schéma imposé, pas de résolution DNS, pas de refus des adresses internes ;
- l'appel `Http::post` suit les redirections par défaut ;
- aucune signature ni aucun secret ; le `company_id` interne est envoyé dans le corps ;
- la règle est créée par toute Company qui a le module `core.workflows` et le droit `automations.manage` (`routes/company.php` l. 588-598), et ses `actions` ne sont validées que comme `array` (`WorkflowRuleController` l. 38).

**Risque** : un administrateur Company peut faire appeler par le serveur une adresse interne (SSRF), par exemple `http://127.0.0.1:…` ou les métadonnées d'un hébergeur.

**Proposition** :

- appliquer **immédiatement** un correctif de sécurité minimal, avec un GO distinct puisque la mission interdit tout développement : HTTPS obligatoire, refus des IP privées après résolution, pas de redirection ;
- remplacer ensuite l'action par le service signé du lot 6.

Je ne l'ai **pas** corrigé dans cette mission, qui est d'analyse seulement.

## 4. Synchronisation bidirectionnelle : risques et parades

| Risque | Scénario | Parade |
|---|---|---|
| **Boucle** | Leezr écrit chez X → X émet un webhook → Leezr réécrit → … | `origin=connection:{id}` ; pas de réémission vers la source ; empreinte inchangée = aucune écriture |
| **Doublons** | Un salarié créé des deux côtés avant le rapprochement | Rapprochement initial obligatoire (aperçu) ; clés de correspondance ordonnées ; pas de fusion automatique |
| **Écritures concurrentes** | Modification simultanée dans Leezr et chez X | Empreinte de la dernière synchronisation + versions → conflit, pas d'écrasement |
| **Écrasement par un mapping erroné** | Une colonne vide écrase 300 adresses | Garde-fou de volume ; « vide n'écrase pas » par défaut ; simulation obligatoire après tout changement de mapping |
| **Propagation de suppressions** | Un salarié absent d'un export partiel est supprimé | Aucune suppression propagée ; une disparition devient une **proposition** de sortie |
| **Données périmées** | Rejeu d'un vieux webhook | Horodatage + `external_version` ; on ignore ce qui est plus ancien que la version connue |
| **Dérive silencieuse** | La synchronisation « réussit » mais diverge | Rapport de réconciliation hebdomadaire (compteurs, échantillon d'empreintes) |

## 5. Tests de sécurité exigés à chaque lot

- Tests d'isolation par route API (Company B → 404, jamais 403 révélateur).
- Tests SSRF : `127.0.0.1`, `localhost`, `169.254.169.254`, `[::1]`, `0.0.0.0`, adresses décimales et octales, DNS rebinding simulé, redirection 302 vers une adresse interne.
- Signature HMAC : altérée, expirée ou rejouée → refus.
- Scopes : chaque champ sensible est absent sans le scope dédié (test d'instantané du JSON).
- Révocation : jeton révoqué → 401 en moins de 60 s.
- Boucle : un aller-retour simulé avec un fournisseur factice ne produit qu'une seule écriture.
