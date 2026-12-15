# M-F — Système de design Leezr

Directive : `MF-DS-directive.md` (arbitrage B — GO prioritaire avant MF-4).
Base technique inchangée : Vuexy + Vue 3 + Vuetify. Aucun framework concurrent : la couche Leezr est un
ensemble de jetons et de règles (`resources/styles/leezr/_identity.scss`) appliqué par-dessus le thème, et des
gabarits réutilisant les composants `App*` existants.

Inspirations (sans copie) : Linear (densité, sobriété), Stripe (tableaux financiers lisibles, montants alignés),
Vercel (surfaces plates, filets fins), Shopify Polaris (listes de ressources : nom + sous-ligne, actions à droite),
Rippling (navigation de domaine à rail latéral).

## 1. Jetons (`--lz-*`)

| Jeton | Rôle |
|---|---|
| `--lz-radius-control` 8px | boutons, champs |
| `--lz-radius-card` 12px | cartes, panneaux |
| `--lz-hairline` | filet 1px (bordures, séparateurs) — clair/sombre |
| `--lz-shadow-card` / `--lz-shadow-pop` | ombre douce de carte / de menu |
| `--lz-tint` / `--lz-hover` / `--lz-band` | fond actif (primaire 8 %), survol, bandeau d'en-tête de tableau |

## 2. Coquille

- Navigation verticale plate (filet, sans ombre) ; élément actif = teinte primaire + texte primaire (plus de dégradé).
- Barre supérieure plate, filet au défilement.

## 3. Gabarits canoniques

| Gabarit | Règle | Référence réelle |
|---|---|---|
| **Domaine à plusieurs pages** | rail de sections à gauche (groupes → pages, compteurs de ce qui attend), page à droite ; bandeau horizontal sous 960px. Classes `lz-section-layout`, `lz-section-rail*`. Remplace les deux barres d'onglets empilées. | Plateforme › Facturation |
| **Liste / tableau** | outils sur une ligne (recherche à gauche, filtres à droite) ; pas de titre répétant celui de la page ; 4–5 colonnes : *qui* (nom + sous-ligne), *état*, *prochaine chose* (montant aligné à droite + date dessous), actions à droite ; en-têtes en casse de phrase sur bandeau ; chiffres tabulaires. | Facturation › Abonnements |
| **Vues d'une page** | une page fusionnée garde chaque ancienne page comme *vue* à sa propre adresse ; le rail ne montre que la page parente ; un sélecteur segmenté discret (`lz-view-switch`) passe d'une vue à l'autre. Pas d'onglet par ancienne page, permissions inchangées. | Contrôle financier, Paiements, Approbations |
| **Page** | `AppPageHeader` : sur-titre (domaine › groupe), titre = la page, une phrase. Pas de bandeau explicatif répété dans le contenu. | toutes les pages Facturation |
| **Fiche (enregistrement)** | retour à la liste ; identité (n° + état) ; contexte (société · date) ; **action principale selon l'état** + menu des autres actions (filtré par permission) ; bande de faits clés (`AppStatStrip`) ; puis le document et l'activité. Les actions d'un objet vivent dans UN composant partagé par la liste et la fiche. | Facture (`_InvoiceActions.vue`) |
| **Enjeux** | une bande `AppStatStrip` dit ce qui est en jeu en tête de page (montant à risque, volumes, seuils) au lieu d'un bandeau coloré. | Relances |
| **File de travail** | une surface, une ligne par type d'incident : quoi, combien, l'action qui le traite (grisée à 0). | Récupération |
| **Cockpit** | chiffres clés ; liste unique « à traiter » (chaque ligne ouvre où agir) ; panneaux opérationnels issus du backend (créances par ancienneté, échéances à venir) ; tendance. Pas d'indicateur sans action possible. | Facturation › Vue d'ensemble |
| **Dialogue** | `AppDialog` : titre + phrase de contexte, fermeture étiquetée, corps défilant, actions stables à droite, plein écran sur téléphone. | dialogues financiers |
| Formulaire long, assistant, paramètres, vides, chargement | `AppDrawer`, `AppFormSection`, `AppSettingsGroup`, `AppEmptyState`, skeletons — à appliquer domaine par domaine (MF-4 → MF-8). | — |

## 4. Exigences transverses

- Accessibilité : `aria-current="page"` sur la page active du rail, focus visible 2px primaire, compteurs avec libellé accessible.
- Responsive : rail → bandeau défilant ; listes sans défilement horizontal de page.
- Mode sombre : jetons redéfinis sous `.v-theme--dark` ; vérifié avec le sélecteur de thème de l'application (captures `sombre-*`).
- Mouvement réduit : transitions coupées sous `prefers-reduced-motion`.
