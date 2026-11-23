# Workforce 6.0 · 15 — Synthèse

## La question

> Comment faire de Leezr une plateforme RH collaborative et intelligente, capable de connecter les logiciels de ses Companies dans les deux sens, avec une solution universelle et des modules dédiés comme ADP, Sage ou Silae ?

## La réponse

**On ne reconstruit pas, on ouvre.** Leezr possède déjà le domaine RH : planning réversible, contrôles légaux déterministes, temps, congés, documents, signature et import de bulletins. Il possède aussi la gouvernance (modules, dépendances, droits, marchés) et les passerelles IA et temps réel. Il lui manque trois choses, qu'il faut construire **une seule fois, de façon horizontale** :

1. **Un socle collaboratif.** Chaque ressource porte une version ; une écriture concurrente reçoit un 409 avec la différence, jamais un écrasement. Les événements sont publiés après le commit, et la présence passe par Reverb, avec SSE en repli.
2. **Une infrastructure d'intégration universelle**, dans le Core et sans métier :
   - une API Leezr v1, avec des identités machine et des scopes limités ;
   - un registre des identifiants externes ;
   - un moteur de synchronisation avec un maître par donnée, la détection des conflits, des garde-fous de volume, un anti-boucle et aucune suppression propagée ;
   - des webhooks signés et protégés contre la SSRF ;
   - une supervision.
3. **Des connecteurs qui sont des modules.**
   - Le **connecteur universel** couvre CSV, SFTP, webhooks et REST en lecture.
   - Le **connecteur de paie générique** fonctionne par fichier, avec un portail pour le prestataire.
   - Les **modules partenaires** n'ajoutent qu'un adaptateur et un mapping par défaut. Ils ne recréent ni webhooks, ni journaux, ni sécurité.

L'IA (propositions revalidées par le moteur légal) et les automatisations (déclencheurs métier, canaux, envois probants) se branchent sur ces fondations.

## Ce qui a été vérifié

| Point | Résultat |
|---|---|
| Existant réutilisable | Inventaire avec preuves dans le code ([01](01-existing-capabilities.md)) |
| Partenaires | Silae et PayFit ont une API vérifiée ; ADP API Central existe, sa couverture France est à qualifier ; Lucca a une API publique ; **Sage Paie et la paie Cegid n'ont pas d'API publique trouvée** ; **les caisses de congés n'ont pas d'API** : elles passent par la DSN du logiciel de paie ([08](08-partner-connectors.md)) |
| Envois probants | AR24 est qualifié eIDAS, mais sa documentation et ses prix ne sont pas publics ; le consentement des salariés est obligatoire ([11](11-notifications-certified-email.md)) |
| Paie | **Leezr contient déjà un moteur de cotisations et une DSN artisanaux** : je propose de les geler et de les requalifier en pré-paie ([09](09-payroll-and-leave-funds.md)) |

## Ce qu'il faut savoir avant de décider

1. **Faille à corriger avant tout.** L'action `webhook` des automatisations Company permet d'appeler une adresse interne du serveur (SSRF) : pas de protection, pas de signature. Le correctif est petit, mais il demande un **GO distinct**, car cette mission interdit le développement ([12](12-security-compliance.md) §3).
2. **Tension doctrinale.** ADR-561 place Workforce en stabilisation. Je propose de distinguer deux catégories (D-1) :
   - l'**infrastructure horizontale** et la **finition**, autorisées ;
   - les **extensions RH** (notes de frais, échanges entre pairs, envois probants, analytique), qui demandent un GO séparé.
3. **Offres commerciales.** Les plans réels sont Starter, Pro et Business ; Free et Enterprise n'existent pas ([13](13-pricing-packaging.md)).
4. **Référence visuelle manquante.** La capture TramitApp citée dans la mission ne m'est pas parvenue. Les prototypes se fondent sur la description fournie.

## Plan de réalisation

| Étape | Lots | Durée indicative | Résultat |
|---|---|---|---|
| Sécurité | L0 | Quelques jours | Faille SSRF fermée |
| MVP « démonstration » | L1 + L2 | ≈ 6 semaines | Planning collaboratif visuel, sans écrasement |
| MVP « plateforme ouverte » | L5 + L6 + L9a | ≈ 10-12 semaines | API documentée, webhooks signés, paie générique par fichier pour **tous** les logiciels |
| Expérience | L3 + L4 + L7 | ≈ 6 semaines | Cockpit RH, centre de demandes, connecteur universel |
| Partenaires | L8 + L9b | ≈ 7 semaines **après** un pilote signé | Premier connecteur API (Silae de préférence), paie bidirectionnelle |
| Intelligence et canaux | L10 + L11 + L12 + L13 | Ensuite | Automatisations, IA RH, envois probants, marketplace |

**Vendable en premier** :

1. connecteur de paie générique et portail du prestataire ;
2. API et webhooks ;
3. planning collaboratif.

## Ce que j'attends de toi

- **GO, GO partiel ou ajustements** sur le plan.
- **Les décisions D-1 à D-9** ([14](14-roadmap.md) §4).
- **Un GO distinct pour le correctif SSRF (L0).**
- **La capture TramitApp (Q-1)** et **le logiciel de paie du premier pilote (Q-2)**.

Aucun développement métier ne commencera avant ces réponses.
