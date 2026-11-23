# Workforce 6.0 · 08 — Modules connecteurs partenaires

> **Statut des informations** : recherche ciblée du 2026-11-23, à partir des pages publiques des éditeurs et de quelques agrégateurs.
> - **Aucune** de ces intégrations n'est disponible aujourd'hui dans Leezr.
> - **Aucun endpoint n'est supposé**.
> - « Non vérifié » signifie : à confirmer par la documentation officielle ou par contrat, **avant** de lancer le lot.

## 1. Tableau de vérification

| Candidat | API officielle | Accès | Authentification | Données et sens (vérifiés) | Webhooks | Bac à sable | Coût | Verdict |
|---|---|---|---|---|---|---|---|---|
| **ADP** | Oui : **ADP API Central** et ADP Marketplace ([fiche FR](https://esi.apps.adp.com/fr-fr/apps/423577/adp-api-central-international), [developers.adp.com](https://developers.adp.com)) | Partenaire marketplace : accord *Developer Participation Agreement*, support des clients communs ([partners.adp.com](https://partners.adp.com/gettingstarted)) ; ou API Central souscrit par **le client** | OAuth 2.0 / OpenID Connect | Modèles « Payroll input », données démographiques, temps (page [API Central](https://www.adp.com/what-we-offer/integrations/api-central.aspx)) ; **couverture France non vérifiée**, selon le produit (Decidium, GXP…) | Non vérifié | Non vérifié | API Central est un produit payant pour le client ; le partenariat est sous contrat | **Candidat sérieux mais à qualifier** : il faut identifier le produit de paie ADP du premier client pilote |
| **Silae** | Oui : portail développeurs Silae (`silae-api.document360.io`), cité par des intégrateurs ([Tellent](https://support.tellent.com/en/articles/11514142-silae-integration), [Factorial](https://factorialhr.com/apps/integration/silae_api)) | Sur demande ; « quelques semaines » selon les intégrateurs | Client secret + clé d'abonnement (selon Tellent) ; **une connexion par dossier** | Intégrations existantes RH → paie (variables, salariés) chez des concurrents : preuve de faisabilité | Non vérifié | Non vérifié | Non publié | **Meilleur candidat France pour un premier pilote**, par sa présence chez les cabinets comptables et ses intégrations existantes |
| **Sage (Paie & RH)** | **Non trouvée** pour Sage 100 Paie France. Un intervenant de la communauté indique l'absence d'API officielle ([forum](https://communityhub.sage.com/fr/sage-100/f/partenaire-sage-100-la-communaute-des-developpeurs/178840/sage-100-france-enterprise-api-documentation/456582)). *Sage Embedded Services* propose des API de paie aux plateformes, sans périmètre France vérifié ([page](https://www.sage.com/fr-fr/sage-embedded-services/)). | Partenariat Sage | Non vérifié | — | — | — | — | **Fichier d'abord** : export au format d'import Sage (à obtenir du client) par le connecteur universel |
| **Cegid** | Cegid HR (Talentsoft) : portail développeurs par modules, dont Core HR ([produit](https://www.cegid.com/global/product/cegid-hr/)). **API de la paie Cegid (Peoplenet, XRP) non trouvée.** | Partenaire ISV | Non vérifié | Core HR (Talentsoft) seulement | Non vérifié | Non vérifié | — | **Non prioritaire** ; fichier pour la paie |
| **PayFit** | Oui : **Partner API** OAuth 2.0 (`partner-api.payfit.com`) et **Customer API** à clé privée ([developers.payfit.io](https://developers.payfit.io)) | Programme partenaire ; un agrégateur signale une **suspension des nouvelles demandes**, non confirmée par PayFit | OAuth 2.0 (partenaire), clé API (client) | Non vérifié en détail | Non vérifié | Non vérifié | — | **Candidat n° 2**, sous réserve de la réouverture du programme |
| **Lucca** | Oui : API REST publique versionnée, OpenAPI téléchargeable ([developers.lucca.fr](https://developers.lucca.fr/documentation/get-started/introduction)) | Ouvert (documentation publique) | OAuth 2.0 ; version choisie par l'en-tête `Api-Version` | Statut « bêta » ambigu ; **pas d'écriture groupée**, pagination obligatoire, limite de 50 requêtes/min par domaine (ancienne API) | Non vérifié | Non vérifié | — | **Bon candidat technique**, mais **concurrent fonctionnel** (SIRH, congés). Cas d'usage : une Company qui garde Lucca pour les congés et Leezr pour le planning. |
| **Caisses de congés payés** (BTP, transport, manutention portuaire) | **Pas d'API pour l'entreprise ou l'éditeur RH.** L'UCF CIBTP centralise les **DSN** des caisses BTP, transport et ports ; le routage se fait par le « code caisse » `S21.G00.40.022` ([protocole](https://www.cibtp.fr/media/commun/1_Documents/adhesion-cotisation/dsn/ac_dsn_webinaire-editeurs-2021-06_partie-1.pdf)). L'API Entreprise ne fournit qu'un **certificat de cotisations** ([data.gouv](https://www.data.gouv.fr/dataservices/api-certificat-cotisations-conges-pays-et-chomage-intemperies-cibtp-bouquet-api-entreprise)). | — | — | La déclaration passe par la DSN du **logiciel de paie** | — | — | — | **Pas de connecteur direct.** Leezr fournit au logiciel de paie les absences et congés justes, et le code caisse dans les données du contrat. **Pertinent pour la Logistique** (caisses transport CICPRR, CICPRM, CICPRP). |
| **Signature électronique** | Adaptateur externe déjà en place (`ExternalSignatureAdapter`, ADR-765) | — | — | — | Oui (HMAC, existant) | — | — | Réutiliser ; le choix du prestataire reste ouvert (NO-GO PROD tant que les identifiants et le niveau eIDAS ne sont pas vérifiés) |
| **Envoi recommandé électronique** | AR24 (Docaposte) : prestataire **qualifié eIDAS** (art. 44), API d'intégration annoncée **sans documentation publique** ([politique AR24](https://www.ar24.fr/wp-content/uploads/2023/06/Politique-et-pratiques-du-service-de-recommande-electronique_v1.0.8.pdf)) | Commercial | Non vérifié | Envoi, preuves de dépôt, de réception, de refus | Non vérifié | Non vérifié | Sur devis | Voir [11](11-notifications-certified-email.md) |
| **Agrégateurs d'API RH** (Apideck, Kombo, Merge…) | Oui : API unifiée couvrant Silae (bêta), PayFit, Cegid Talentsoft… ([Apideck Silae](https://developers.apideck.com/apis/hris/silae-fr)) | Abonnement | OAuth géré par l'agrégateur | Données normalisées, souvent en **lecture** | Selon l'agrégateur | Oui | Abonnement par connexion | **Option stratégique** : plusieurs fournisseurs d'un coup, mais un sous-traitant de données RH en plus et une écriture souvent limitée (D-7) |

## 2. Ordre recommandé

1. **Connecteur de paie générique par fichier** (lot 9). Il couvre **100 %** des logiciels de paie dès le premier jour (Sage, Cegid, ADP, Silae, cabinets) grâce à des modèles d'export et au dépôt des bulletins (DMS M5).
2. **Premier connecteur API : Silae**, sous trois conditions :
   - un client pilote sur Silae, ou un cabinet partenaire ;
   - l'accès API obtenu ;
   - un environnement de test.

   Sinon, **ADP**, si le pilote est client ADP API Central.
3. **PayFit** dès que le programme partenaire est confirmé ouvert.
4. **Lucca**, sur demande d'un client, en lecture des congés vers le planning.
5. **Agrégateur**, s'il faut en quelques semaines plus de 3 fournisseurs en lecture (D-7).

## 3. Grille de qualification à remplir avant chaque lot partenaire

```text
[ ] Documentation officielle lue (URL, version, date)
[ ] Contrat ou conditions d'accès signés ; obligations (support, SLA, marque)
[ ] Bac à sable obtenu ; jeu de données fictif
[ ] Liste des opérations : lecture / écriture, par ressource, prouvées par un appel réel en bac à sable
[ ] Webhooks : existence, signature, rejeu
[ ] Limites : débit, taille, pagination, fenêtres de maintenance
[ ] Couverture : pays, produits de l'éditeur (ex. ADP Decidium vs GXP)
[ ] Coût : partenaire, client, par appel ou par connexion ; qui paie
[ ] DPA / sous-traitance RGPD ; localisation des données
[ ] Plan de sortie : que devient la donnée si la connexion est révoquée
```

Le module ne passe au statut `published` (catalogue Platform) **qu'avec cette grille complète**. Avant cela, il reste `draft`, visible seulement par Platform.

## 4. Exemple complet : module ADP

Le parcours suppose **ADP API Central souscrit par le client** et un produit de paie ADP qui expose les « Payroll inputs ». C'est à vérifier.

```mermaid
sequenceDiagram
  autonumber
  participant P as Platform
  participant C as Admin Company
  participant L as Leezr
  participant A as ADP API Central
  P->>L: publie le fournisseur adp v1.0 (FR) + module connector_adp (minPlan pro)
  C->>L: Catalogue › ADP › Activer
  L->>L: marché FR ✓ · plan ✓ · requires: integrations, workforce, workforce_payroll
  L-->>C: « Ces modules seront activés : Intégrations (inclus), Pré-paie (+x €) » → confirmer
  C->>L: Connecter (client_id + certificat/secret fournis par ADP au client)
  L->>A: jeton OAuth (client credentials) + appel de test sans effet
  A-->>L: OK + périmètre autorisé
  L-->>C: Capacités disponibles pour CE contrat : ✓ variables de paie (envoi) · ✓ salariés (lecture) · ✗ bulletins (non exposés)
  C->>L: Active « Variables de paie », maître = Leezr ; « Salariés », lecture, rapprochement par matricule
  L->>A: lecture des salariés (aperçu, sans écriture)
  L-->>C: Aperçu : 48 rapprochés · 2 sans matricule · 1 doublon probable → à traiter
  C->>L: Confirme le rapprochement
  Note over L: external_ids alimenté
  L->>L: 25 du mois : période figée, variables validées (pré-paie)
  L->>A: envoi des variables (idempotent, lot = période)
  A-->>L: accusé / statut
  L-->>C: Cockpit : « Variables envoyées à ADP · 48/48 acceptées »
  alt bulletins non exposés par l'API
    C->>L: dépose le PDF des bulletins (DMS M5) → rapprochement déterministe → Mes bulletins
  end
  C->>L: Pause / Révoquer → jetons détruits, flux arrêtés, historique conservé
```

**Ce que le module ADP contient** :

- un manifeste ;
- un adaptateur (OAuth, appels, normalisation) ;
- des modèles de mapping par défaut ;
- des libellés.

**Ce qu'il ne contient pas** :

- de webhooks ;
- de journaux ;
- de tables de synchronisation ;
- d'écran de supervision ;
- de stockage de secrets.

Tout cela appartient au moteur ([07](07-universal-integration-engine.md)).

## 5. Connecteur générique de prestataire de paie (sans API fournisseur)

C'est le cas du **cabinet comptable** ou du gestionnaire de paie externe. Une **identité « prestataire »** est créée par la Company.

- **Qui l'utilise** : un utilisateur invité dans un rôle `payroll_provider`, ou une identité machine.
- **Ce qu'il voit** : un portail limité, plus l'API v1 avec les scopes `payroll_variables:read`, `payroll_returns:write` et `documents.payslip:write`.
- **Son périmètre** : seulement les périodes que la Company a **transmises**.

| Action du prestataire | Mécanisme |
|---|---|
| Recevoir les variables | Notification, puis téléchargement de l'export de la période (modèle choisi) ou `GET /api/v1/payroll-periods/{id}/variables` |
| Consulter les données autorisées | Fiches limitées aux champs du modèle, sans données sensibles sauf accord explicite |
| Accuser réception | Bouton ou `POST /api/v1/payroll-periods/{id}/acknowledge`, horodaté et journalisé |
| Signaler une correction | Fil de commentaires par salarié et par variable : la période revient « à corriger » côté Company |
| Déposer des fichiers de retour | Journal de paie, OD comptables, avec antivirus (pipeline existant) |
| Déposer les bulletins | PDF multipage → rapprochement déterministe M5.2 → publication contrôlée |
