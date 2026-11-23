# Workforce 6.0 · 13 — Packaging commercial (proposition, aucun plan modifié)

## 1. Constat

- Les plans existants sont `starter`, `pro` et `business` (`PlanRegistry`).
- Les modules sont vendus inclus, ou en option par siège (`addon_pricing`, par exemple Workforce : 5, 15 ou 50 salariés inclus selon le plan, puis un dépassement par salarié).
- Les offres **Free** et **Enterprise** citées dans la mission **n'existent pas**. Les créer est une décision commerciale distincte (D-8), qui ne fait pas partie de cette mission.

## 2. Quatre familles de valeur

| Famille | Contenu | Logique de prix |
|---|---|---|
| **Socle Workforce** | Personnes, contrats, planning, temps, congés, socle collaboratif (versions, temps réel), centre de demandes, cockpit | Existant : par siège. Le collaboratif est **inclus** : c'est de la qualité, pas une option. |
| **Infrastructure d'intégration** | API Leezr, comptes de service, webhooks, connecteur universel (CSV, SFTP, REST), supervision | Incluse avec des **quotas par plan** ; quotas supérieurs en option |
| **Modules partenaires** | Connecteur de paie générique, Silae, ADP, PayFit, Lucca… | Option **par connexion et par mois**. Le coût éventuel facturé par le partenaire est refacturé ou intégré, mais toujours affiché. |
| **Extensions premium** | IA RH, planning assisté, communications certifiées, analytique RH, automatisations avancées, notes de frais (D-1) | Option avec quota ; **à l'usage** pour les canaux payants (SMS, WhatsApp, LRE) |

## 3. Proposition par plan (correspondance avec les plans existants)

| Capacité | Starter | Pro | Business | Enterprise (à créer, D-8) |
|---|---|---|---|---|
| Socle Workforce + collaboratif | ✓ | ✓ | ✓ | ✓ |
| Cockpit RH, centre de demandes | ✓ | ✓ | ✓ | ✓ |
| Import et export CSV (connecteur universel, mode manuel) | ✓ | ✓ | ✓ | ✓ |
| API Leezr : comptes de service / requêtes par minute | 1 / 60 | 5 / 300 | 20 / 1 200 | Sur mesure |
| Webhooks sortants | 2 | 10 | 50 | Sur mesure |
| SFTP et synchronisations planifiées | — | ✓ | ✓ | ✓ |
| Connecteur de paie générique (fichier + portail prestataire) | Option | ✓ | ✓ | ✓ |
| Connecteurs partenaires par API | — | Option par connexion | Option (1 inclus) | Inclus (n) |
| OAuth pour applications partenaires (marketplace) | — | — | ✓ | ✓ |
| IA RH : quota mensuel | — | Option | ✓ (quota) | ✓ (quota élevé, IA locale possible) |
| Communications certifiées (LRE) | À l'usage | À l'usage | À l'usage | Tarif négocié |
| SMS, WhatsApp | À l'usage | À l'usage | À l'usage | Tarif négocié |
| Bac à sable développeur | — | ✓ | ✓ | ✓ |
| Support des intégrations | Documentation | E-mail | Prioritaire | Dédié, SLA |

Une offre « Free », si elle est décidée, pourrait se limiter à un nombre très restreint de collaborateurs, sans API ni connecteur. Ce n'est qu'une suggestion, à décider en D-8.

## 4. Coûts des partenaires et frais d'usage

| Coût | Qui le supporte | Affichage |
|---|---|---|
| Abonnement API exigé par l'éditeur (ex. ADP API Central, souscrit par **le client**) | Le client, directement chez l'éditeur | L'écran du connecteur l'indique **avant** l'activation : « nécessite un abonnement ADP API Central » |
| Frais de partenariat Leezr ↔ éditeur | Leezr, amortis dans le prix du module | — |
| Coût à l'unité (SMS, WhatsApp, LRE, IA au-delà du quota) | Refacturé à l'usage avec une marge | Compteur mensuel, plafond réglable, blocage avant dépassement |
| Agrégateur (D-7) | Leezr, par connexion active | Intégré au prix du module |

La facturation à l'usage s'appuie sur la **Billing V2 existante**, avec ses lignes de consommation (ADR-632). Aucun nouveau moteur de facturation.

## 5. Ce qui peut se vendre vite (ordre de mise sur le marché)

1. **Connecteur de paie générique par fichier + portail du prestataire** (lot 9 réduit). Valeur immédiate, sans dépendance à un éditeur : « fini la ressaisie pour le cabinet ».
2. **API Leezr + webhooks signés** (lots 5-6). C'est l'argument « plateforme ouverte » pour les DSI et les grands comptes.
3. **Planning visuel collaboratif** (lots 1-2). C'est la démonstration commerciale, comparable aux suites du marché.
4. **Premier connecteur API** (Silae ou ADP) dès qu'un pilote est signé.
