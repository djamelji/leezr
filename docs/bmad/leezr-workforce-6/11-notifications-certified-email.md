# Workforce 6.0 · 11 — Centre de communication, notifications et envois probants

> **Révision du 2026-11-23** : un **centre de communication unique**, consommateur du bus d'événements ([04](04-collaboration-realtime.md)). Un événement métier peut produire plusieurs effets contrôlés, **sans doublon**, et une demande sans réponse **remonte** au niveau suivant.

## 1. Une seule chaîne

```mermaid
flowchart LR
  EV["Événement métier<br/>(outbox, seq, event_id)"] --> BUS["Bus"]
  BUS --> CC["Centre de communication<br/>règles · préférences · regroupement · dédup"]
  BUS --> RT["Temps réel<br/>(l'écran ouvert se met à jour)"]
  CC --> INAPP["Notification in-app<br/>(centre existant)"]
  CC --> MAIL["E-mail"]
  CC --> PUSH["Push (PWA)"]
  CC --> SMS["SMS"]
  CC --> WA["WhatsApp Business"]
  CC --> TG["Telegram"]
  CC --> CERT["Envoi probant / LRE"]
  CC --> ESC["Escalade planifiée"]
  CERT --> PROOF["Preuves au coffre (DMS)"]
```

Ce qui existe et que l'on garde :

- `NotificationDispatcher` : in-app, SSE et e-mail, avec les **préférences par sujet** (`NotificationTopicRegistry`, `NotificationPreference`) ;
- l'outbox du planning ;
- `WorkflowDispatcher` et `ActionExecutor` ;
- le coffre documentaire.

Un nouveau canal = **un adaptateur** derrière le centre de communication.

## 2. Sans doublon, sans rafale

| Règle | Mécanisme |
|---|---|
| Un événement → une notification par destinataire et par sujet | Clé de dédoublonnage `(event_id, user, topic)` |
| Écran ouvert → pas d'e-mail redondant | Si l'utilisateur est **présent** sur la vue concernée, l'in-app suffit ; l'e-mail ou le push part seulement s'il n'a pas vu la notification dans un délai (réglable) |
| Regroupement | 12 shifts publiés pour un salarié → **un** message « Votre planning de la semaine 48 est publié » (outbox existante du planning) |
| Heures calmes | Aucun push ou SMS la nuit, sauf pour une catégorie « urgente » déclarée |
| Canal unique pour un même message | Ordre de préférence du destinataire (in-app → push → WhatsApp → SMS → e-mail) ; on ne renvoie pas le même contenu sur tous les canaux |

## 3. Escalade des demandes sans réponse

Pour chaque type de demande (congé, échange, note de frais, document), une règle d'escalade est déclarée :

1. **J0** : notification au validateur.
2. **Délai 1** (par exemple 48 h) : relance au validateur, plus une mention dans son cockpit.
3. **Délai 2** : escalade au niveau supérieur (responsable du manager, ou RH avec le droit « voir tout »), selon la politique de délégation existante (ADR-808.1).
4. Le demandeur voit l'état : « En attente depuis 3 jours · relancée · transmise à Emma ».

Chaque étape est un **événement** (`request.reminded`, `request.escalated`) : la file du nouveau validateur s'actualise en direct.

## 4. Déclencheurs, scénarios et matrice

La matrice complète « événements → modules → utilisateurs → effets » est en [04](04-collaboration-realtime.md) §8. Scénarios de référence :

| Scénario | Chaîne |
|---|---|
| Congé | Demande → manager (escalade possible) → validé → planning, soldes, pré-paie → salarié notifié |
| Shift modifié après publication | Salarié notifié (regroupé) ; si la politique l'exige, accusé de lecture demandé |
| Contrat signé | Dossier et intégration actualisés → RH notifiée |
| Bulletin publié (par connecteur ou dépôt) | Portail actualisé → salarié notifié → cockpit Paie : n remis |
| Échec de synchronisation | Administrateur des intégrations notifié → correction → reprise |
| Document à remettre de façon probante | **Brouillon** de communication → validation humaine → envoi probant → preuves au dossier |

## 5. Trois niveaux de communication, toujours distincts

| Niveau | Exemples | Valeur | Libellé dans Leezr |
|---|---|---|---|
| **Notification ordinaire** | In-app, e-mail, push, SMS, WhatsApp, Telegram | Information | « Envoyé », « Lu » (si le canal le permet) |
| **Accusé technique** | Lecture in-app, accusé de dépôt SMTP, accusé de réception d'un prestataire | Trace interne horodatée | « Accusé technique du … » |
| **Service de confiance qualifié** | Lettre recommandée électronique qualifiée eIDAS (art. 44) | Effet juridique défini par le droit applicable | « Recommandé électronique qualifié : dépôt, remise, refus » |

- Les mots « certifié » et « recommandé » ne sont **jamais** employés pour les deux premiers niveaux.
- Les communications probantes sont **soumises à une vérification juridique par Market** :
  - consentement préalable du destinataire particulier en France ;
  - durée de conservation des preuves ;
  - prestataires qualifiés acceptés.

  Elles restent indisponibles sur un marché tant que cette vérification n'est pas faite.

## 6. Prestataires

La vérification ciblée du plan initial est conservée.

| Canal | Candidat | Constat | Point d'attention |
|---|---|---|---|
| LRE qualifiée | AR24 (Docaposte) | Qualifié eIDAS ; documentation de l'API et tarifs non publics | Consentement préalable du salarié, à recueillir et conserver ([guide DGE](https://www.entreprises.gouv.fr/files/files/Publications/2021/Guides/2021-lettre-recommandee-electronique-guide-pratique.pdf)) |
| WhatsApp | WhatsApp Business Platform (Meta) | Messages modèles facturés à l'unité, y compris les messages « utilitaires » depuis le 2026-10-01 ; tarif France à confirmer ([Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing)) | Modèles approuvés, numéro vérifié, consentement, sous-traitant hors UE |
| Telegram | Telegram Bot API | **Non vérifié dans cette mission** : coût, localisation et conditions à qualifier avant le lot | Option Company désactivée par défaut ; information des salariés |
| SMS | À qualifier au lot | — | Coût unitaire, expéditeur, désinscription |
| Push | Web Push (PWA) | Sans fournisseur tiers obligatoire | iOS : PWA installée |

**Coûts** :

- SMS, WhatsApp et LRE sont facturés à l'usage, avec un **plafond mensuel** par Company ;
- un dépassement entraîne un blocage, précédé d'un avertissement ([13](13-pricing-packaging.md)).
