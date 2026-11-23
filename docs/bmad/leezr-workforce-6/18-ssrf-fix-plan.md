# Workforce 6.0 · 18 — L0 : correctif SSRF de l'action webhook des automatisations

> **Statut** : spécification prête à implémenter, **non implémentée**. L'implémentation et le déploiement exigent chacun une **autorisation distincte** du propriétaire.
> La faille n'a **pas** été exploitée, et aucune donnée n'a été modifiée. Les relevés ci-dessous ont été faits en lecture seule.

## 1. Constat

| Élément | Détail |
|---|---|
| Code | `app/Core/Automation/ActionExecutor.php`, `executeWebhook()` (l. 82-96), appelé par `Jobs/ProcessWorkflowJob.php` (l. 84) dans un job de file |
| Validation actuelle | `filter_var($url, FILTER_VALIDATE_URL)` seulement : `http://`, `127.0.0.1`, `169.254.169.254`, `localhost`, ports quelconques acceptés |
| Appel | `Http::timeout(10)->post($url, …)` : les **redirections sont suivies** par défaut (Guzzle) et la réponse est lue entièrement |
| Charge utile | `trigger_topic`, `payload` complet de l'événement, `rule_id`, **`company_id` interne**, `executed_at` ; aucune signature |
| Qui peut configurer | Toute Company qui a le module `core.workflows` et le droit `automations.manage` (`routes/company.php` l. 595-598) ; `actions` validées seulement comme `array` (`WorkflowRuleController` l. 38 et 63) |
| Exposition actuelle | DEV : **0 règle d'automatisation, 0 action webhook** (lecture du 2026-11-23). La correction n'a donc **aucun impact de compatibilité sur DEV**. PROD : non consultée dans cette mission (aucune intervention PROD). Un comptage en lecture seule est à faire au moment du GO de déploiement. |
| Gravité | Élevée : un administrateur Company peut faire émettre par le serveur des requêtes vers le réseau interne ou les métadonnées d'un hébergeur, en aveugle, sans lire la réponse (*blind SSRF*). Le risque d'atteinte est réel, celui d'exfiltration plus faible. |

## 2. Correctif proposé (périmètre minimal, indépendant de Workforce 6.0)

### 2.1 Un service unique : `OutboundUrlGuard`

Il est placé dans le Core, sans métier, et sera réutilisé ensuite par les webhooks, le SFTP et le REST du lot F5.

1. **Schéma** : `https` uniquement. `http` n'est autorisé que si l'environnement est `local` ou `testing` **et** si le drapeau de configuration l'autorise explicitement.
2. **Hôte** : refus des noms `localhost`, `*.localhost`, `*.local`, `*.internal`, et des noms sans point.
3. **Résolution DNS par le serveur** de toutes les adresses A et AAAA. Une adresse est **refusée** si elle appartient à l'une de ces plages :
   - IPv4 : `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10` (CGNAT), `127.0.0.0/8`, `169.254.0.0/16` (link-local et **métadonnées cloud**), `172.16.0.0/12`, `192.0.0.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, `224.0.0.0/4`, `240.0.0.0/4`, `255.255.255.255` ;
   - IPv6 : `::1`, `::`, `fc00::/7`, `fe80::/10`, `ff00::/8` ; adresses IPv4 encapsulées (`::ffff:0:0/96`) revérifiées en IPv4 ;
   - écritures détournées (décimale `2130706433`, octale `0177.0.0.1`, hexadécimale) : normalisées par la résolution, puis comparées.
4. **Épinglage de l'IP** : la connexion se fait **à l'adresse validée** (option `CURLOPT_RESOLVE`, ou `curl` `resolve`). Cela empêche le *DNS rebinding* entre la validation et l'appel.
5. **Ports** : 443 par défaut ; liste autorisée configurable (443, 8443).
6. **Pas de redirection** (`allow_redirects=false`) ; une réponse 3xx est un échec journalisé.
7. **Limites** : délai de connexion de 3 s, délai total de 10 s ; corps de réponse **non lu** au-delà de 64 Ko.
8. **Liste de refus Platform** : IP publiques du VPS, domaines de l'application, configurables.
9. Le contrôle est appliqué **à l'enregistrement de la règle** (erreur 422 explicite) **et à chaque envoi** : la résolution DNS peut changer entre les deux.

### 2.2 Validation de la règle

- `WorkflowRuleController` valide **chaque action** selon son type :
  - `webhook` : `config.url` est obligatoire et doit passer `OutboundUrlGuard` ;
  - les clés inconnues sont refusées.
- Le message d'erreur indique la cause (« adresse interne refusée », « HTTPS obligatoire »), **sans révéler** la résolution DNS interne.

### 2.3 Secrets et signature

- À la création d'une action webhook, un **secret** par action est généré.
  - Il est stocké **chiffré** (cast `encrypted`).
  - Il est affiché **une seule fois**.
  - Il peut être tourné à la demande.
- **En-tête** : `Leezr-Signature: t={timestamp},v1={HMAC-SHA256(secret, t + "." + body)}`, plus `Leezr-Event-Id` pour la déduplication côté destinataire.
- **Charge utile allégée** :
  - `company_id` interne retiré, remplacé par un identifiant public opaque ;
  - `payload` limité aux identifiants et types de ressource, comme les futurs webhooks F5.

### 2.4 Compatibilité des automatisations existantes

- **Les règles existantes ne sont pas modifiées en base.**
- **À l'exécution**, une règle dont l'URL ne passe plus le contrôle :
  - n'envoie rien ;
  - journalise `blocked_destination` dans `WorkflowExecutionLog` ;
  - marque l'action « à corriger » ;
  - notifie l'administrateur de la Company.
- **Les règles valides continuent de fonctionner.** Elles reçoivent un secret à la première exécution après la mise à jour ; l'administrateur le consulte une fois depuis l'interface. La signature est ajoutée **sans retirer** les champs attendus pendant une période de transition de 30 jours, à l'exception de `company_id`, retiré immédiatement (donnée interne).
- **Inventaire avant déploiement** : un comptage en lecture seule des règles webhook (DEV : 0) et une liste des Companies concernées en PROD, à faire au moment du GO.

## 3. Tests anti-SSRF exigés

| Test | Attendu |
|---|---|
| `http://example.com` en production | 422 « HTTPS obligatoire » |
| `https://127.0.0.1`, `https://localhost`, `https://[::1]`, `https://0.0.0.0` | Refus |
| `https://169.254.169.254/latest/meta-data` | Refus (métadonnées) |
| `https://10.0.0.5`, `https://192.168.1.1`, `https://172.16.0.1`, `https://100.64.0.1` | Refus |
| `https://2130706433`, `https://0177.0.0.1`, `https://0x7f.0.0.1` | Refus |
| `https://[::ffff:127.0.0.1]` | Refus |
| Nom public qui résout vers `127.0.0.1` (résolveur simulé) | Refus à l'enregistrement **et** à l'envoi |
| Rebinding : première résolution publique, seconde interne (résolveur simulé) | Refus à l'envoi ; aucune connexion ouverte |
| Destination publique qui répond 302 vers `http://127.0.0.1` | Aucune redirection suivie, échec journalisé |
| Port 22 ou 6379 | Refus |
| URL valide | Envoi avec `Leezr-Signature` correcte, vérifiée par un récepteur de test |
| Rotation du secret | L'ancien secret ne valide plus après la rotation |
| Règle existante avec une URL interne | Aucun envoi, `blocked_destination` journalisé, administrateur notifié, règle intacte en base |
| Isolation | Une règle de la Company A ne peut pas lire ni modifier le secret d'une règle de la Company B |

Les tests utilisent `Http::fake()` et un **résolveur DNS injectable**. **Aucun appel réseau réel vers une adresse interne n'est fait dans les tests.**

## 4. Livraison proposée

- **Taille** : S (2 à 3 jours, tests compris).
- **Fichiers touchés** :
  - `ActionExecutor` ;
  - `WorkflowRuleController` ;
  - nouveau `app/Core/Security/OutboundUrlGuard.php` ;
  - une migration additive pour le secret chiffré des actions, **ou** le stockage du secret dans `config` de l'action, avec chiffrement applicatif (à arbitrer : la seconde option évite toute migration) ;
  - un test Feature ;
  - un ADR.
- **Ordre** :
  1. GO d'implémentation ;
  2. commit local et suite complète ;
  3. GO de déploiement DEV ;
  4. GO de déploiement PROD, avec l'inventaire des règles en lecture seule.
