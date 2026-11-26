# E — Audit des automatisations

**États distingués :**
- **Développé** : le code existe.
- **Configuré** : la tâche est planifiée dans `routes/console.php`.
- **Exécuté** : elle a tourné sur leezr.test, d'après le heartbeat et ses traces.
- **Opérationnel** : effet métier vérifié.

**Constat d'environnement sur leezr.test :**
- aucun planificateur global ne tourne, conformément à la règle du projet ;
- `workforce:presence-health` répond `not_running` (« Executed : NO, scheduler unknown, detector last run never ») ;
- **aucune tâche Workforce n'est donc exécutée sur leezr.test**, et l'interface le dit pour la détection (bandeau orange).

| Tâche / déclencheur | Développé | Configuré | Exécuté (leezr.test) | Opérationnel (preuve clone) | Effets de bord, pannes, reprise |
|---|---|---|---|---|---|
| `workforce:detect-presence-incidents` (toutes les 5 min) / `presence-local-check` (isolée) | oui | oui | non | **oui**, avec la commande isolée : 8 incidents, 11 notifications, santé « active » | idempotente ; rattrapage borné ; notifie propriétaire et exploitation, une seule fois le manager direct (GA-20) |
| Notifications de présence | oui | via la détection | non | oui (sujets enregistrés) | — |
| `workforce:absence-justifications` (rappels aux 3/4, passage en retard) | oui | **non** (par conception) | non | oui en `--apply` manuel (retard posé) | **aucune planification ni aucun signal de santé** : en production, rien ne passe en retard (GA-12) |
| Notifications d'absence (attendu, reçu, décidé, retard, rappel) | oui (registre) | **sujets absents de `notification_topics`** | — | **non** : aucune notification dans l'application, e-mail de repli seulement | GA-06 |
| `leave:accrue` (le 1er du mois à 02:00) | oui | oui | non | oui ; idempotente pour un même mois | **accepte un mois futur**, `balance_after` incohérent (GA-18) |
| `leave:consume-due` (chaque jour à 01:00) | oui | oui | non | non rejouée | sans elle, les absences approuvées restent « réservées » (soldes négatifs, GA-16) |
| `leave:close-period` (manuelle, simulation par défaut) | oui | non (volontaire) | — | bloquée (règles non validées) | conforme |
| `workforce:apply-amendments` (chaque jour à 00:10) | oui | oui | non | non rejouée | avenants signés non appliqués tant que la tâche ne tourne pas |
| `workforce:escalate-requests` (à la 15ᵉ minute de chaque heure) | oui | oui | non | non rejouée | — |
| `workforce:flush-planning-notifications` (chaque minute) | oui | oui | non | non rejouée | file `workforce_planning_notification_outbox` (les publications du clone ont notifié directement) |
| `workforce:signature-expire`, `purge-time-positions` | oui | oui | non | non rejouées | — |
| Antivirus des justificatifs (`documents.scanner`) | oui | **`none` sur leezr.test** | — | simulé seulement | tout dépôt refusé tant que ClamAV n'est pas installé (GA-11) |
| `scheduler:heartbeat` | oui | oui | non | — | utilisé par la santé de présence uniquement |
| Pré-paie, DSN | manuel | — | — | DSN : non (mapping non configuré, aucune déclaration) | — |

## Défauts transverses
1. **Une seule santé couverte** : la page Platform « santé du système » et `presence-health` ne couvrent que la détection de présence. Les autres tâches dont dépend Workforce (acquisition, consommation, avenants, justificatifs, file de notifications) n'ont pas d'indicateur « dernière exécution / en retard ».
2. **Fonctions présentées comme actives sans l'être** :
   - « délai de justification », rappels et retard sont configurables par type, alors que rien ne les exécute ;
   - les notifications RH de justificatif sont décrites (ADR-909) mais ne partent pas dans l'application.
3. **Reprise après interruption** : la détection et `absence-justifications` savent rattraper. `leave:accrue` rattrape mois par mois, sans contrôle d'ordre ni de futur.

## Recommandations
- Un registre « tâches Workforce » avec, pour chaque tâche : planifiée, dernière exécution, prochaine, retard, erreurs. Il est affiché à la société (ce qui la concerne) et à la Platform.
- Planifier `absence-justifications` aux côtés de la détection, sous la même garde.
- Test d'invariant : tout sujet du `NotificationTopicRegistry` existe en base après déploiement.
