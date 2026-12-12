# LC-1.2 — Mandat : l'écran appairé affiche ses indicateurs, sans se mettre en veille (2026-12-12)

**Origine** : premier test réel du propriétaire sur DEV (iPhone appairé par QR code). Une fois connecté, l'écran n'affichait que son état de connexion, et l'iPhone se mettait en veille.
**Décision ChatGPT Architecte** : GO LC-1.2 avant LC-2.

## Réponses aux questions

| Question | Décision |
|---|---|
| Q1 — LC-1.2 avant LC-2 | Oui |
| Q2 — Indicateurs choisis ou profils prédéfinis | Choix des indicateurs par appareil, filtré par les permissions de l'opérateur. Les profils prédéfinis viennent en LC-4, et l'attribution doit permettre de les ajouter sans être refaite. |
| Q3 — Données nominatives | Non : uniquement des agrégats |

## Exigences

- **Application Live Cockpit**
  - Elle est déclarée dans le registre des applications d'appareils, avec les capacités `cockpit.metric.{clé}`.
  - Même registre d'indicateurs et même cache que LC-1, sans aucun calcul dupliqué.
- **API appareil.** Elle vérifie, à chaque appel :
  - l'identité et le statut de l'appareil ;
  - son application ;
  - les capacités accordées ;
  - les droits actuels du responsable ;
  - l'activation des modules.
  - Réponses `no-store`.
- **Appairage**
  - L'opérateur choisit les indicateurs, regroupés par famille, avec recherche et sélection multiple.
  - L'écran explique ce qui manque pour pouvoir approuver.
- **Modification ultérieure** des indicateurs depuis la fiche de l'appareil, **sans réappairage**.
  - Elle respecte RBAC, la confirmation, le second facteur frais, l'audit et la revérification des droits.
  - Ce n'est pas l'intégralité de DM-4.
- **Affichage**
  - Une fois l'appairage terminé, l'application attribuée s'affiche automatiquement, sans retour à une page de connexion.
  - Grille adaptative réutilisable en LC-3 : valeurs, unités, devises, libellés, qualité, fraîcheur.
  - États prévus : aucun indicateur, chargement, erreur, connexion interrompue, autorisation retirée.
  - Polling de 30 s jusqu'à LC-2.
  - **Jamais « LIVE »** tant que le transport temps réel n'est pas actif.
  - Ni animation, ni rotation, ni profil définitif. La référence artistique de LC-3 reste la capture du propriétaire.
- **Anti-veille** (Screen Wake Lock, dans le shell générique)
  - Actif seulement pour une application active et visible, dans l'onglet leader.
  - Gérer `visibilitychange`, le relâchement du verrou par le système, sa reprise et les restrictions système. Afficher discrètement l'état réel.
  - Libérer le verrou quand l'application n'est plus active ou autorisée.
  - Aucun contournement par vidéo ou audio.
- **Sécurité**
  - Les données dont l'autorisation est retirée disparaissent de l'écran dès que le retrait est détecté.
  - Pendant une coupure réseau, les dernières valeurs autorisées peuvent rester affichées en mémoire, signalées comme non actualisées.
  - Aucune donnée financière dans `localStorage`, IndexedDB ou un cache PWA.
- **Qualité et couverture historique** : un ratio calculé exactement depuis une date n'est pas une estimation. La couverture est indiquée, la qualité reste exacte.

## Recette obligatoire

- Appairage par QR code :
  - avec TOTP ;
  - avec un code de secours à usage unique.
- Affichage automatique du contenu attribué.
- Deux appareils affichant des indicateurs différents.
- Modification des indicateurs sans réappairage.
- Retrait des droits du responsable.
- Tentative d'accès à un indicateur non attribué.
- Suspension et révocation.
- Désactivation du module.
- Coupure réseau et reconnexion.
- Anti-veille :
  - actif, puis libéré ;
  - repris après un retour au premier plan.
- Navigateur incompatible.
- **Test sur un iPhone réel, avec le verrouillage automatique d'iOS activé.** L'écran doit rester allumé au-delà du délai de verrouillage.
- Android si un appareil est disponible.
- Build et suite PHP complète.

## Gouvernance

- Commit local et ADR, captures et rapport de recette.
- Accord requis avant toute publication sur DEV.
- LC-2 reprend ensuite, après validation architecturale de sa conception.
- Aucun déploiement en production.
