# C — Nouvelle architecture des menus

## Principes

1. **Un niveau de choix par écran.** Le menu latéral choisit le domaine ; la page choisit la vue. Il n'y a jamais de
   barre d'espace qui répète le menu (supprimer « Planning · Temps & pointages · Absences · Mon activité »).
2. **Groupes métier stables**, identiques pour toutes les sociétés. Seules les entrées changent, selon les modules
   actifs et les permissions : Accueil, À décider, ÉQUIPE, PLANNING & TEMPS, FINANCE, DOCUMENTS, ACTIVITÉ (modules du
   métier), Réglages.
3. **Tout vient des manifestes**, comme aujourd'hui. On change les clés de groupe et l'ordre dans `NavGroupRegistry`
   et les manifestes, pas le mécanisme (`NavBuilder` filtre déjà par module, permission et portée).
4. **Les réglages ne sont jamais dans un espace opérationnel.** Types d'absence, rôles et champs vont dans Réglages ;
   l'espace opérationnel garde un lien contextuel « Régler » (icône engrenage) vers la bonne section.
5. **Le personnel est séparé de la gestion.** « Mon activité » n'apparaît pas dans un espace de gestion. Un manager y
   accède par l'avatar (« Mon espace ») ou par le bloc « Moi » de l'Accueil.
6. **Aucune adresse n'est supprimée.** Les anciennes routes deviennent des alias (règle ADR-766, pas de nouveau 403).
7. **Simplifier n'est pas autoriser.** Chaque entrée reste soumise à sa permission serveur ; l'UI ne fait que cacher
   ce qui est déjà refusé.

## Company — gestion (propriétaire, RH, manager)

```
Accueil                         ← fusion Accueil + Vue RH (rôle-adaptatif)
À décider  [11]                 ← boîte unique : congés, absences & justificatifs, pointages, incidents,
                                  feuilles de temps, embauches à vérifier, signatures, documents à valider
ÉQUIPE
  Personnes                     ← vues : Tous · En cours d'embauche · Sans accès · Sortis ; registre Contrats en vue
  Communication                 ← annonces (le reporting part dans « Rapports » de chaque domaine)
PLANNING & TEMPS
  Planning                      ← Semaine · Jour · Postes · Mois ; calques : absences, couverture, conformité
  Temps                         ← Aujourd'hui · Présences · Feuilles de temps
  Absences                      ← Absences & demandes · Justificatifs · Soldes  (Calendrier = calque du Planning)
FINANCE
  Paie                          ← périodes (écran à étapes) · Régularisations · Déclarations
  (Facturation)                 ← quand le module invoicing existera (ADR-563)
DOCUMENTS
  Documents                     ← À traiter · Entreprise · Collaborateurs · Signatures
ACTIVITÉ                        ← modules du métier (ici : Expéditions ; demain : Flotte…)
  Expéditions
Réglages                        ← hub unique, Modules & abonnement compris
```

**Gain** : 15 entrées et 31 onglets deviennent 11 entrées et environ 20 onglets (mesure à refaire après la refonte).
Plus aucune barre d'espace en double ni de troisième niveau, sauf les vues du Planning.

### Ce qui sort du menu
| Aujourd'hui | Devient | Pourquoi |
|---|---|---|
| Vue RH | Accueil (bloc « L'équipe aujourd'hui » + planning du jour) | doublon d'indicateurs et de liste « à traiter » |
| Demandes & validations | **À décider** (entrée de premier niveau, avec compteur) | la décision est le travail quotidien n° 1 ; elle ne doit pas être enfouie dans ÉQUIPE |
| Embauches | vue « En cours d'embauche » de Personnes + élément de À décider (« à vérifier ») | une embauche est une personne en devenir |
| Contrats | vue « Contrats » de Personnes (registre) + fiche | le contrat appartient à la personne |
| Communication & reporting | Communication (annonces) ; reporting déplacé dans « Exporter / Rapports » des domaines | deux métiers sans lien |
| Modules | Réglages › Modules & abonnement (+ raccourci dans le menu avatar du propriétaire) | action rare ; aujourd'hui sous l'en-tête « RÉGLAGES » mais hors du hub |
| Barre d'espace Planning/Temps/Absences/Mon activité | supprimée | répète le menu |
| Onglet « Types d'absence » | Réglages › Travail & RH › Types d'absence | configuration ≠ opération |
| Onglet « Rôles & autorisations » de Personnes | Réglages › Accès & sécurité (la fiche garde « Rôle » dans son en-tête) | doublon |
| « Configurer les champs » (Personnes) | Réglages › Organisation › Informations demandées | doublon avec Catalogues |

### Variantes par profil (mêmes groupes, entrées filtrées par le serveur)
- **Manager** : Accueil (son équipe), À décider (son périmètre `*_team`), Personnes (son équipe), Planning, Temps,
  Absences. Pas de Paie, pas de Réglages (sauf lecture d'organisation si la permission existe).
- **Gestionnaire de paie** : Accueil (échéances paie), À décider (filtré « paie »), Paie, Temps (lecture et
  verrouillage).
- **RH sans paie** : tout sauf FINANCE.

## Company — salarié et indépendant (mobile d'abord)

```
Aujourd'hui      ← ma journée : prochain créneau ; Pointer / Déclarer / rien selon le MODE EFFECTIF ;
                   ce qui m'attend (pièce à fournir, signature, demande refusée)
Planning         ← mon planning (semaine), échanges de créneaux
Absences         ← demander, justifier, mes soldes (seulement si salarié avec droits à congés)
Documents        ← reçus, bulletins, à fournir, à signer   (fusion Mon espace + « Documents reçus »)
Profil           ← identité, sécurité, préférences
```

- **Disparaît pour le salarié** : « Temps & pointages », qui est aujourd'hui une page de manager (« Employé »,
  « Les pointages apparaîtront ici quand vos employés commenceront à pointer », « Générer une feuille de temps »).
  Il voit ses heures dans Aujourd'hui › « Mes heures ».
- **Mode Pointage** : bouton « Pointer l'arrivée » en tête.
- **Mode Déclaration** : « Déclarer ma semaine » en tête.
- **Forfait jours** : « Confirmer ma journée ».
- **Indépendant** : pas d'Absences congés payés ni de bulletins. Il voit « Prestations » et « Documents » (R6).
- **Sur mobile**, le menu Vuexy (tiroir) suffit si les entrées passent de 4 à 5 entrées non redondantes. Une barre
  de navigation basse serait plus naturelle mais **n'existe pas dans le stock UI** (`resources/ui/presets/navigation`
  n'a que vertical et horizontal). Il faut une décision et une consignation dans `06-ui-policy.md` (D-UX-3).

## Platform

```
COCKPIT
  Tableau de bord            ← rôle-adaptatif : un opérateur voit SA file (support, gouvernance, finance)
CLIENTS
  Entreprises                ← Entreprises · Utilisateurs · Journal
  Support & messages         ← fusion Messagerie + Communications (Réception · Tickets · Contenus · Délivrabilité · Documentation)
FINANCE
  Facturation
OFFRE
  Modules                    ← modules entreprise et plateforme (une liste filtrable, pas deux sous-onglets)
  Plans
  Métiers (JobDomains)       ← avec « Données demandées » en onglet du métier
RÉGLEMENTATION
  Marchés                    ← par pays : Général · Statuts juridiques · Langues · Règles & conventions · Jours fériés · Entreprises
  Modèles de contrat
  Catalogue produit Workforce← ex-« Référentiels Workforce », lecture seule, libellés lisibles
ACCÈS
  Opérateurs & rôles         ← Utilisateurs · Rôles · Journal
SYSTÈME
  Opérations                 ← Santé · Sécurité · Consommation · Automatisations · Temps réel · Alertes (6, sans doublon)
  Paramètres                 ← un seul niveau d'onglets : Identité · Sécurité · Notifications · Langues & devises · Fonctions avancées · Thème
```

- Les Marchés sortent de Paramètres › International › Marchés (3 niveaux) et deviennent une entrée de premier niveau.
  Le Market est un objet métier, pas un paramètre.
- Un opérateur non super-admin a un tableau de bord. Aujourd'hui « gov-mgr » arrive sur Catalogue et « support-only »
  sur Communications.
- Les clés brutes ne sont visibles que dans un champ « Clé technique » replié, réservé au super-admin.
- Chaque entrée reste soumise à sa permission Platform. Les sections vides disparaissent, comme aujourd'hui.

## Mise en œuvre (sans nouveau moteur)
- `NavGroupRegistry` : nouvelles clés et nouvel ordre (`decide`, `team`, `time`, `finance`, `documents`, `activity`,
  `settings`), et retrait de la barre d'espace (`time-space-views`).
- Manifestes des modules : changement de `group` et d'ordre des entrées ; les vues « Embauches » et « Contrats »
  passent en routes filles de Personnes avec alias.
- Le compteur de « À décider » vient d'un read-model unique, réutilisé par l'Accueil, le menu et la boîte
  (voir F, lot U1).
- Un test invariant « aucune barre de navigation ne répète le menu » et « chaque compteur à traiter vient de la même
  source ».
