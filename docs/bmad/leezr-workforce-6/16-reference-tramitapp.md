# Workforce 6.0 · 16 — Analyse de la référence TramitApp

> **Sources fournies par le propriétaire le 2026-11-23** :
> - la page française enregistrée « TramitApp | Logiciel RH pour la gestion des temps et le planning » (HTML) ;
> - la capture du tableau de bord animé.
>
> **Méthode** :
> - J'ai lu le texte visible et les **scènes animées**. Leurs libellés sont portés par des attributs `data-t`, que j'ai extraits dans l'ordre d'affichage.
> - Je n'en tire **aucune hypothèse sur la technologie interne** de TramitApp : seuls les comportements visibles et les fonctions annoncées sont analysés.
> - Aucun élément graphique n'est copié : Leezr garde son langage V22.

## 1. Promesse affichée

- « **La technologie RH pilotée par des agents** » : l'IA automatise, l'humain garde la maîtrise, et une équipe humaine reste joignable.
- « Le service RH voit **tout à jour dans un tableau de bord unique** » ; « Ce qui se passe dans votre équipe, **en direct** ».
- « Chacun fait ses démarches **depuis son mobile** » : appli, web, borne, tablette, WhatsApp et Telegram, et « la personne qui organise reçoit tout sur le web ».

**Ce que cela veut dire pour Leezr.** L'expérience recherchée n'est pas une addition d'écrans. C'est un **espace vivant**, dans lequel chaque action d'un salarié, d'un manager, de l'IA ou d'un système externe :

- apparaît immédiatement chez toutes les personnes concernées ;
- fait passer un état visible d'une valeur à une autre (« En attente → Validée ») ;
- alimente un fil d'activité commun.

## 2. Les sept scènes et ce qu'elles démontrent

### Scène 1 — Tableau de bord RH « en direct » (capture fournie)

Le tableau de bord est entouré de personnes. Chaque carte bascule d'un état à l'autre **au moment où la ligne correspondante du tableau se met à jour** :

| Acteur (carte) | Transition | Ligne du tableau qui change |
|---|---|---|
| Responsable : « Valide la proposition de l'IA — Dépassement d'Omar » | En attente → Validée | Planning semaine 43 : « 1 alerte » devient « Conforme à vos règles » ; Omar passe de **48 h** à **40 h** ; Sara reprend le samedi |
| Salarié : « Demande à changer de créneau — Jeudi 23 le soir » | Envoyée → Validée | Cellule jeudi de Luis surlignée |
| Salarié : « Signe son contrat — depuis son mobile » | En attente → Signé | Signature électronique : « Contrat · Iván Soto » passe de « À signer » à « Signé » |
| Salariée : « Pose des congés — du 3 au 7 novembre » | En attente → Validés | Congés : les jours 3 à 7 se colorent |
| Salariée : « Envoie une note de frais — avec une photo, 23,40 € » | Envoyée → Validée | Notes de frais : « À vérifier » devient « Validée » |
| Salarié : « Pointe son arrivée — par WhatsApp à 07:58 » | Envoi → Pointé | Gestion des temps : **41/45 → 42/45 présents**, « En direct » |
| Salariée : « Reçoit son bulletin — octobre, dans son portail » | Nouveau → Consulté | Paie : « 0 remis » devient « 128 remis », octobre « Remis » |

Le fil en bas déroule les mêmes faits en phrases :

- « L'IA détecte un dépassement… » ;
- « Changement de créneau validé : Luis, jeudi soir » ;
- « Contrat d'Iván signé avec horodatage » ;
- « Omar a commencé son service · 07:58 » ;
- « Bulletins de paie d'octobre remis ».

La scène se termine sur « **Aujourd'hui, tout est à jour à la Boutique Rivoli** ».

### Scène 2 — Planning généré par l'IA

1. Le responsable « Demande le planning de la semaine — depuis le web », puis clique sur **Générer**.
2. La grille affiche les salariés × L…D, avec codes M, S et N, « CP » (congés payés), « Repos » et une ligne **Couverture** (3/3, 2/2).
3. Une **alerte** apparaît : « Iván : 10 h de repos — sous le repos minimum que vous avez fixé ».
4. Elle est **résolue** : « Iván se repose vendredi et l'IA répartit son service ».
5. Côté salariés :
   - « Reçoit son créneau — dans l'app » ;
   - « **Propose un échange — mardi, avec Ana** » ;
   - « Consulte son créneau ».

Le texte de la page précise :

- Le besoin s'écrit en phrase (« combien de personnes par créneau, sur quel site, à quelles conditions »).
- L'IA « transforme cette phrase en **modèle** » puis génère le planning en tenant compte des congés, des absences et des repos.
- On « le vérifie, l'ajuste et le publie ».
- Pour un changement de créneau, un **assistant guide** le salarié pour « le demander, le céder ou l'échanger » ; le manager valide.

### Scène 3 — Relevé des temps multicanal en direct

Table « Pointages du jour » :

| Salarié | Canal | Arrivée | Départ | Heures |
|---|---|---|---|---|
| Ana Ruiz | App · GPS | 07:00 | — | — |
| Omar Ali | WhatsApp | 07:58 | — | — |
| Antonio Gil | Borne · PIN | 06:00 | 14:02 | 8 h 02 |
| Elena Mora | Web | 09:12 | — | — |
| Jorge Sanz | Telegram | 06:00 | 14:00 | 8 h 00 |

Les lignes s'ajoutent au fil des cartes « Pointe son arrivée / son départ ». Annonces associées :

- « Sur WhatsApp et Telegram, un agent IA enregistre le pointage et **demande la localisation si elle manque** » ;
- position relevée **uniquement au moment du pointage** ;
- retards et heures supplémentaires **comparés au créneau planifié** ;
- relevé téléchargeable à tout moment.

### Scène 4 — Dossier numérique vivant

- Une responsable (« Laura Ruiz, Responsable · Boutique Rivoli ») voit la **complétude passer de 0 % à 100 %** à mesure que les éléments arrivent :
  - contrat en signature électronique avancée, « Signé » ;
  - bulletin d'octobre « Remis dans son portail », puis « Lu » ;
  - congés « Validés » ;
  - note de repas « Photo depuis le mobile », « Validée » ;
  - **communication certifiée** « Changement d'horaires », « Remise ».
- Les pièces ont chacune leur preuve :
  - contrat : « Horodatage qualifié » ;
  - bulletin : PDF, net ;
  - note de frais : ticket ;
  - communication : « Remise et ouverte ».

### Scène 5 — Assistance humaine

Un chat de support (« 3 autres personnes de l'équipe disponibles maintenant ») : la demande d'une RH pour créer 12 comptes devient « Envoyez-nous le fichier Excel et nous le chargeons aujourd'hui ». Côté produit, la page annonce l'**import massif depuis Excel avec l'IA**, et MAI, un assistant IA qui passe la main à un humain.

### Scène 6 — Plusieurs appareils, une seule activité

« Activité du jour · Tous les sites » : chaque ligne naît d'un appareil différent, affiché à côté.

| Ligne | Appareil |
|---|---|
| Marta : Pose des congés, 3 au 7 nov., bouton **Valider**, puis « Validés » | Appli mobile (« Envoyer la demande ») |
| Antonio : Pointe sur la borne à 06:02, « Arrivée » | Borne « Usine de Lille » (« Bonjour, Antonio · arrivée 06:02 ») |
| Lucía : Pointe son arrivée par WhatsApp à 10:00, « Pointée » | Conversation WhatsApp (« Arrivée 10:00 ✓✓ — Arrivée enregistrée — Salon Centre-ville ») |
| Pablo : Signe son contrat, « Signé » | Tablette (« Signé · horodatage qualifié ») |

### Scène 7 — Données connectées

Cruasan (un éditeur de paie espagnol), ChatGPT, Claude, Gemini, Mistral, Zapier, WhatsApp, Telegram, Excel, API REST, webhooks, SFTP, SSO et SCIM.

La page annonce :

- « Votre assistant IA (ChatGPT, Claude, Gemini ou Mistral) **connecté à vos données RH** » ;
- **SCIM** (création et suppression automatiques des utilisateurs) ;
- SSO ;
- des flux sans code avec Zapier.

## 3. Fonctions annoncées absentes du plan du 2026-11-23

| Fonction | Statut dans Leezr | Prise en compte (révision) |
|---|---|---|
| Fil d'activité commun, en direct, tous sites | Absent (notifications individuelles seulement) | Socle vivant F1 + cockpit ([04](04-collaboration-realtime.md), [05](05-planning-cockpit-ux.md)) |
| Planning à partir d'une phrase (« modèle » puis génération) | Absent | IA niveau 2 ([10](10-ai-assistant.md)), scénario 17-§4 |
| Assistant salarié pour demander, céder ou échanger un créneau | Remplacements par le manager seulement | Lot F2 ([05](05-planning-cockpit-ux.md)) |
| Pointage WhatsApp, Telegram, borne PIN, QR, géolocalisation au pointage | `source` ∈ manual, mobile, kiosk, import ; pas de géolocalisation ni de messagerie | Pointage multicanal F4 ([05](05-planning-cockpit-ux.md) §4), scénario 17-§3 |
| Complétude du dossier qui évolue en direct | Complétude calculée (ADR-858), non diffusée | Dossier vivant F3 |
| Notes de frais avec photo du ticket | Absent | Module d'extension `workforce_expenses` (D-1) |
| Communication certifiée « remise et ouverte » | Absent | [11](11-notifications-certified-email.md) |
| Assistant externe (ChatGPT, Claude…) connecté aux données RH | Absent | Serveur MCP Leezr ([10](10-ai-assistant.md) §6) |
| SCIM, SSO | Absents | Ajoutés à l'infrastructure d'intégration ([07](07-universal-integration-engine.md) §7) |
| Entretiens d'évaluation générés par l'IA, dispositif d'alerte | Absents | **Hors périmètre 6.0** (extensions RH, à décider plus tard) |

## 4. Ce que Leezr fera différemment (et mieux)

- **Le direct est vérifiable.** L'indicateur « En direct » n'apparaît que si la connexion **et** la séquence d'événements sont intactes ; sinon l'interface affiche « Actualisé il y a … » ([04](04-collaboration-realtime.md) §6).
- **L'IA propose, le moteur légal tranche** : toute proposition de planning est revalidée par `ShiftRuleValidator` avant d'être affichée comme « conforme ».
- **Aucune écriture perdue** : versions, conflits expliqués, fusion des modifications indépendantes.
- **Les systèmes externes vivent dans le même flux.** Un bulletin déposé par le logiciel de paie fait progresser la ligne Paie du cockpit et le portail du salarié, exactement comme une action interne.
