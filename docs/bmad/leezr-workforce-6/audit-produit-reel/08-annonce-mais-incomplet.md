# 08 — Fonctionnalités annoncées mais incomplètes

> « Annoncé » = promis par un ADR, un rapport de lot, un libellé d'écran ou la doc 16. Constat observé sauf mention C.

| Fonctionnalité | Où elle est annoncée | Réalité constatée | Écart |
|---|---|---|---|
| Suivi des retards et absences | Vue RH (« En retard »), plan ADR-865 (pointage) | calcul en direct seulement, jamais historisé, « Terminé » sans pointage | G01, G03 |
| Rapprochement prévu / réel | Temps & pointages | heures prévues décalées d'1 h | G02 |
| Feuilles de temps « validées » pour la paie | ADR-824, lot 7 | validables avec anomalie ouverte, sans code d'absence | G04 |
| Types d'absence maladie, maternité, paternité, sans solde | liste « Type d'absence » | refusés faute de solde (maladie vérifiée) | G05 |
| Tolérance d'arrivée (`arrival_tolerance_minutes`) | politique société (C) | non réglable à l'écran ; Vue RH utilise 10 min fixes | G09 |
| Remplacement guidé (ADR-717) | menu du créneau | réservé au congé approuvé ; inaccessible pour un absent non déclaré | G12 |
| Couverture | planning (« affectés sur requis ») | planifiée, jamais réelle | G21 |
| Heures de nuit / dimanche | moteur de feuille (C) | calculées, ni affichées ni exportées ; fériés absents | G17 |
| Reports et plafonds de congés | réglages du type | paramètres stockés, non appliqués (doc 41) | G24 |
| Reporting retards / présence | Communication & reporting | 0 tant qu'aucune feuille n'est validée | G26 |
| Signature électronique | Documents | interne, non qualifiée (affiché) | — (honnête) |
| Kiosque, WhatsApp, SSO, SCIM | intégrations | indisponibles, affichés comme tels | — (honnête) |

Aucune « fausse fonctionnalité » (bouton factice simulant un succès) n'a été trouvée : les manques sont des absences ou
des refus serveur, pas des simulations.
