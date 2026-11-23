# Workforce 6.0 · 10 — Assistant IA RH

## 1. Socle existant (à réutiliser tel quel)

`app/Core/AI` fournit déjà :

- la passerelle `AiGatewayManager` ;
- les adaptateurs Anthropic, Ollama (local) et Null ;
- les politiques par Company (`AiPolicy`, `AiPolicyResolver`) ;
- les quotas (`AiQuotaManager`) et le journal des requêtes (`AiRequestLog`) ;
- le registre des contrats de module (`AiModuleContractRegistry`) ;
- la gouvernance Platform (`AiGovernanceCrudService`).

L'assistant RH est donc un **contrat de module IA de plus**, pas un nouveau moteur.

## 2. Capacités et garde-fous

| Capacité | Données utilisées | Sortie | Application | Niveau de risque |
|---|---|---|---|---|
| Suggérer un planning, ou combler un trou de couverture | Shifts, couverture, compétences, disponibilités, **résultats du contrôle légal** | Liste de propositions classées, chacune **revalidée** par `ShiftRuleValidator` | Brouillon seulement ; publication humaine | Moyen |
| Résoudre un conflit d'horaires | Shifts en conflit, règles | Deux ou trois options expliquées | Choix humain | Faible |
| Proposer des remplaçants | Disponibilités, compétences, heures cumulées | Candidats classés avec leur motif | Le manager propose, le salarié accepte | Moyen |
| Détecter des anomalies | Pointages, temps, absences | Liste d'anomalies avec explication | Aucune action automatique | Faible |
| Identifier les données de paie manquantes | Contrôles de pré-paie (déterministes) | Résumé en langage clair, priorisé | Aucune | Faible |
| Préparer une communication | Contexte choisi par l'utilisateur | Brouillon | Envoi humain | Faible |
| Résumer la semaine RH | Événements agrégés | Résumé | — | Faible |
| Expliquer une règle | Règles de temps de travail configurées, convention | Explication **citant** la règle Leezr | — | Faible ; mention « explication, pas avis juridique » |
| Assister la configuration d'un connecteur | Métadonnées de mapping (noms de colonnes, exemples **anonymisés**) | Proposition de mapping | Validation humaine + simulation | Moyen |
| Diagnostiquer une synchronisation échouée | Codes d'erreur, `sync_items` sans donnée personnelle | Cause probable + action | — | Faible |

**Le contrôle légal reste déterministe.** L'IA ne décide jamais qu'une règle est respectée : c'est `ShiftRuleValidator` qui tranche. Elle ne peut proposer **que des options déjà acceptées** par le validateur.

## 3. Règles non négociables

1. **Droits** : l'assistant agit **avec les droits de l'utilisateur**. Il ne voit et ne propose que ce que l'utilisateur pourrait voir ou faire, et chaque outil de l'assistant appelle les read-models existants avec le même acteur.
2. **Aucune action sensible automatique** : publication, validation de congé, envoi de paie, sortie d'un salarié et envoi probant exigent toujours un clic humain, avec un aperçu.
3. **Minimisation** :
   - les données envoyées au fournisseur d'IA sont **pseudonymisées** (identifiants opaques à la place des noms) dès que c'est possible ;
   - aucune donnée de santé, NIR ou IBAN, jamais ;
   - motif d'absence réduit à sa catégorie.
4. **Cadre** :
   - l'IA est désactivée par défaut ;
   - son activation par la Company donne un consentement explicite d'administrateur, avec le fournisseur, la région de traitement et la durée de conservation affichés ;
   - Platform choisit les fournisseurs autorisés par marché ;
   - option **Ollama local** pour les Companies qui refusent un fournisseur externe.
5. **Traçabilité** :
   - chaque requête est journalisée (`AiRequestLog`, existant) ;
   - chaque proposition appliquée porte `origin=ai_suggestion` et l'identifiant de la requête, dans l'audit.
6. **Coûts** :
   - quotas par Company (existant) ;
   - consommation visible ;
   - au-delà du quota, dégradation propre : « suggestions indisponibles ce mois ».

## 4. Coûts et limites

- **Coût variable** par requête (jetons).
  - Une suggestion de planning pour 30 salariés sur une semaine représente quelques milliers de jetons d'entrée, si le contexte est **pré-agrégé** par le serveur : on envoie les trous, les candidats et les contraintes, pas tout le planning.
  - Les chiffres précis sont à mesurer au lot 11, sur un échantillon DEV.
- **Commercialisation** : option « IA RH » avec un quota mensuel par plan, et un dépassement facturé ou bloqué selon le choix de la Company ([13](13-pricing-packaging.md)).
- **Limites** :
  - qualité variable : les propositions sont toujours revalidées ;
  - latence de quelques secondes : traitement asynchrone, avec un indicateur ;
  - indisponibilité du fournisseur : repli sur l'adaptateur Null, l'interface reste utilisable sans IA.

## 5. Tests d'acceptation

- Un manager n'obtient jamais de proposition impliquant un salarié hors de son périmètre (test sur le contexte envoyé).
- Aucune proposition retenue n'enfreint une règle : 100 % des sorties sont revalidées.
- Le contexte envoyé ne contient aucun NIR, IBAN ni motif médical (test sur la charge utile, IA simulée).
- Avec l'IA désactivée, aucune requête ne part, et l'interface masque les suggestions.
