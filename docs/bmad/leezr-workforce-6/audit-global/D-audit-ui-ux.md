# D — Audit UI/UX

**Méthode.**
- Crawl des menus réels : 16 personas, 91 pages et 192 onglets cliqués, avec mesures de débordement, de texte tronqué, de boutons sans nom, d'alertes et de clés brutes.
- Captures commentées ci-dessous (`captures/`).
- Accessibilité : axe-core WCAG 2 A/AA, plus 25 tabulations par page, sur ordinateur et sur mobile.
- Question posée à chaque écran : **un responsable non technicien sait-il où aller, quoi faire et ce qui va se passer ?**

## 1. Navigation et architecture

| Constat | Capture / trace | Effet pour un non-technicien | Réf. |
|---|---|---|---|
| Le domaine « Absences » est sous « Planning & temps », mais son vocabulaire reste celui des congés : onglet « Types de congés », bouton « Nouveau type de congé », colonne « Payé », sous-titre « Demandes, calendrier et soldes » | `abs-a0-types-tab.jpg` | il ne comprend pas qu'il peut créer « Absence autorisée » ou « Accident de trajet » ici | GA-24 |
| Le **dossier d'absence** (justificatifs, contrôle, arrêt de travail / AT) ne s'ouvre que depuis la **Journée** d'une personne. La liste des absences ne l'ouvre pas et ne montre pas l'état du justificatif | `jus-4-rh-demandes.jpg` | la RH ne trouve pas où contrôler les justificatifs | GA-09 |
| Le statut **salarié / indépendant** se change dans « Prestations » de l'onglet Temps & absences | `people-indep-Temps_absences.jpg` | une donnée d'identité fondamentale reste introuvable | GA-19 |
| Menu libre-service conditionné par le rôle d'accès (Collab : ni « Mon activité » ni « Temps ») | crawl `multi` | le salarié ne voit pas son planning ni ses absences | GA-21 |
| Libellés du menu latéral tronqués (« Demandes & validatio… », « Communication & rep… ») | `crawl-manager-…communications.jpg` | lecture approximative | GA-35 |
| « Communication & reporting » : onglet « Reporting RH » visible pour quatre profils, avec un toast rouge d'erreur dès l'arrivée | idem | une erreur s'affiche alors qu'il n'a rien fait | GA-32 |
| Bon point : bandeau honnête « La détection automatique ne s'exécute pas (tâches planifiées inactives) » sur Absences et Temps | `abs-a0-types-tab.jpg` | il sait que les retards ne sont pas relevés | — |

## 2. Formulaires, dialogues, messages

| Constat | Capture | Réf. |
|---|---|---|
| « Déclarer une absence » : les trois boutons de mode se chevauchent (« JournPlusieurs jo Heures ») | `abs-c-c3-maladie.jpg` | GA-23 |
| Même dialogue : « Justificatif obligatoire : il sera attendu (délai 48 h) » au-dessus d'un champ « Justificatif (facultatif) » | idem | GA-23 |
| Heures sur un type compté en jours : explication claire et suggestions, mais celles-ci incluent « Congé maternité » et « Congé paternité » pour une heure | `abs-c-c7-heures-jours.jpg` | GA-23 |
| Messages serveur en anglais dans un écran français (remplacement, paie, modification d'un créneau publié) | `chain2.json`, `payroll*.json` | GA-29 |
| Pré-paie « Calculé 0 salarié » ; la raison (54 exclusions) n'apparaît qu'en anomalies, en anglais | `chain2-u4-prepaie-novembre.jpg` | GA-02 |
| Notification « Votre demande : acceptée » pour une absence que le salarié n'a pas demandée ; nature de santé nommée | SQL `notification_events` | GA-24, GA-25 |
| Bon point : « Mon activité » forfait jours explique pourquoi aucun solde n'est calculé (période de référence absente) | `me-forfait-mobile.jpg` | — |
| Bon point : la fiche dit « Le statut, le régime du contrat, le suivi du temps et la rémunération sont indépendants » et signale « Statut salarié avec un contrat freelance : à vérifier » | `people-indep-*` | — |

## 3. Tableaux, écrans trompeurs

| Constat | Capture | Réf. |
|---|---|---|
| Soldes : chaque type sans solde devient une colonne (« Absence personnelle », « Absence autorisée »…) avec « 0 jour » en rouge ; maladie et AT en négatif ; la dernière colonne est coupée (« ACCIDENT ») | `c5-soldes.jpg` | GA-16 |
| Fiche › Temps & absences : les créneaux de maladie et d'AT restent « Publié » sans marque d'absence | `people-horaire-Temps_absences.jpg` | GA-26 |
| Aperçu de clôture : code `annual_leave` affiché ; le reste est clair (« Hypothèse seulement… ») | `c5-soldes.jpg` (bas) | GA-33 |
| Liste des types : aucune colonne de politique (catégorie, justificatif, unité) | `abs-a0-types-tab.jpg` | GA-34 |

## 4. Mobile, thème sombre

- « Mon activité » mobile, en clair et en sombre (salarié, forfait) : aucun débordement horizontal, aucun texte tronqué détecté (`me-salarie-mobile*.jpg`, `me-forfait-mobile.jpg`).
- Mobile : la tabulation parcourt le menu de navigation **masqué** (Accueil, Planning…) avant le contenu.

## 5. Accessibilité (axe-core, critique et sérieux)

| Page | Ordinateur | Mobile |
|---|---|---|
| Planning | label ×4 (critique), contraste ×58, progressbar sans nom ×48, champs ARIA ×3 | label ×4, contraste ×16 |
| Absences | label ×2 | label ×2, contraste ×3 |
| Types d'absence | label ×2, tooltip sans nom ×30 | label ×2, tooltip ×28, contraste ×11 |
| Temps | label ×6, champs ARIA ×6 | label ×6, `aria-required-children` (critique), contraste ×11 |
| Pré-paie | champs ARIA ×4 | idem |
| Demandes | contraste ×3 | contraste ×16 |
| Fiche Sal | (mineur) | contraste ×4 |
| Mon activité | label ×7, contraste ×18, 1 focus invisible | label ×7, contraste ×20 |

Aucun lien d'évitement : il faut plus de 5 tabulations pour quitter le menu. Détail : `traces/a11y.json`. Voir GA-30.

## 6. Parcours à simplifier (mesurés)

| Parcours | Aujourd'hui | Cible |
|---|---|---|
| Contrôler un justificatif reçu | connaître la personne et la date → Planning → Journée → absence → dossier (≥ 5 clics, aucun point d'entrée) | file « Justificatifs » → dossier (2 clics) |
| Préparer la paie mensuelle (55 salariés) | 55 générations de feuille, puis 55 soumissions, approbations et verrouillages (≥ 220 actions), sinon exclusion silencieuse | lot aligné sur la période, puis une validation |
| Qualifier un retard de son équipe (manager) | impossible avec le rôle livré (403) | depuis la notification, 2 clics |
| Dire qu'un salarié est indépendant | fiche → Temps & absences → Prestations → Changer le statut | à l'embauche ; visible dans l'identité |
