# 02 — Comparatif fonctionnel TramitApp / Leezr

> Sources publiques consultées le 2026-11-24 : tramitapp.com (accueil), /software-control-horario/,
> /software-planificacion-de-turnos/, /gestion-turnos-incidencias/, /blog/nueva-app-tramitapp/. Légende TramitApp :
> **D** décrit concrètement sur la page · **A** annoncé sans détail · **?** non décrit / non vérifiable. Leezr : état
> **observé** dans cet audit ou les recettes précédentes.

| Capacité | TramitApp | Leezr |
|---|---|---|
| Pointage app / web / QR / géolocalisation | D (QR personnel, IP autorisée, GPS) | ✓ (web, mobile, QR de site, géoloc proportionnée) |
| Kiosque / reconnaissance faciale | A (tablette, PIN, visage) | ✗ (non livré, affiché comme tel) |
| WhatsApp / Telegram / Teams / Slack | D (WhatsApp) / A | ✗ (indisponible, affiché comme tel) |
| Pauses | ? (non décrit) | ✓ (début / fin, règles de durée, compte à rebours) |
| Plusieurs périodes par jour | ? | ✓ (lot 5.1) |
| Heures sup. par type (jour / nuit / férié), solde converti | D | partiel : HS identifiées ; nuit / dimanche calculés mais non exposés ; pas de férié ni de solde |
| Retards | A (classements « retrasos ») | partiel : « En retard » en direct, non historisé, non notifié |
| Absences / pointages manquants | D (« falta un fichaje » → création a posteriori) | partiel : correction manager ; **aucune absence présumée** |
| Clôture automatique des journées ouvertes | D (« se cierran solas ») | ✗ (demande de correction après 12 h) |
| Rappels automatiques à qui n'a pas pointé | D (« avisos automáticos ») | ✗ |
| Corrections tracées (motif, marquage « modifié ») | D | ✓ (motif obligatoire en correction ; **pas en création manuelle**) |
| Rapprochement planning / présence dans le même tableau | D | partiel : Temps & pointages (heures prévues **décalées d'1 h**) |
| Carte de couverture (couvert / partiel / non couvert) | D | partiel : couverture planifiée par poste ; **pas réelle** |
| Remplacement / créneau ouvert aux qualifiés | D (réaffectation en masse) / A (qualifiés) | partiel : remplacement guidé **seulement** si congé approuvé ; pas de compétences |
| Rotations, modèles | D | ✓ modèles de semaine ; rotation par séquences ✗ |
| Échanges de créneaux | D (collègue + manager) | ✓ |
| Confirmation des créneaux par le salarié | D | ✗ |
| Planification IA | D (optionnel, brouillon) | ✗ (non revendiqué) |
| Alertes de repos / HS au planning | D (non garanties) | ✓ validateur de règles + sureffectif |
| Demandes congés / absences avec validation | D | ✓ congés ; ✗ absence maladie sans solde |
| Justification d'incident par le salarié | ? | ✗ |
| Documents, signature (doigt / avancée), bulletins | D | ✓ (signature interne, non qualifiée) |
| Notes de frais (lecture du ticket) | D | ✓ déclaration + justificatif (antivirus requis) ; lecture IA ✗ |
| Communication probante, canal d'alerte éthique | A | partiel : accusé technique ; probant ✗ |
| Rapports inspection du travail, Excel | D / A | partiel : exports CSV et reporting ; pas de rapport « inspection » |
| API / SFTP / SSO / SCIM | A | API v1 ✓ ; SFTP / SSO / SCIM ✗ |
| Intégration paie (A3) | D | fichier de variables générique ✓ ; connecteurs nommés ✗ |

## Limites de vérification
Aucun compte TramitApp : seules les pages publiques ont été lues. Les définitions de retard, les destinataires
d'alertes et le flux de justification **ne sont pas décrits** par l'éditeur ; ils ne servent pas de référence.

## Lecture
TramitApp documente surtout la **boucle incident** (détection, rappel, clôture, correction, export paie) et la
**couverture réelle**. C'est précisément le manque principal de Leezr. Leezr est en avance sur la gouvernance, les
politiques de temps datées, les pauses et les périodes multiples.
