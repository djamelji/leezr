# 09 — Recommandations UX/UI et wireframes

> Toutes les propositions se composent avec le stock Vuexy existant (VDataTable, VChip, VList, VNavigationDrawer,
> VAlert, VTimeline) — aucun composant nouveau. À valider avant tout développement (BMAD : décision puis preset).

## R1 — Vue RH : file « À traiter » unique
Une seule liste triée par urgence remplace « En retard » + « Anomalies » + « Terminé ».

```
┌ Vue RH ─ aujourd'hui 17:52 ─────────────────────────────── [Tous les sites ▾] ┐
│ À TRAITER (5)                                                                 │
│ ● Sal Arie      Absence présumée · attendue 13:47 · aucun pointage   [Actions▾]│
│ ● Marc Olivier  En retard · 34 min (tolérance 15)                    [Actions▾]│
│ ● Thomas B.     Pointage ouvert depuis hier 09:02                    [Corriger]│
│ ○ Léa Garnier   Attendue · tolérance jusqu'à 17:55                            │
│ Actions▾ : Appeler · Justifier (type) · Marquer injustifiée · Corriger ·      │
│            Trouver un remplaçant                                              │
├───────────────────────────────────────────────────────────────────────────────┤
│ Présents 9 · Attendus 3 · Absents (congé) 2 · Repos 31        compteurs cliquables
└───────────────────────────────────────────────────────────────────────────────┘
```
Critère : un clic sur un compteur filtre la liste ; les compteurs sont identiques dans Temps & pointages.

## R2 — Temps & pointages : colonne « Écart » nommée
`Prévu 09:00–17:00 (heure locale) · Réel 10:20–17:05 · Retard 80 min · Départ +5` au lieu de `matched −75`.

## R3 — Fiche incident (tiroir)
```
┌ Incident · Paul Lefebvre · lun. 23 nov. ───────────── ┐
│ Créneau 09:00–17:00 · Site Lyon · aucun pointage       │
│ Chronologie : 09:15 retard ouvert → 17:00 absence      │
│   présumée → 24/11 08:00 relance manager               │
│ Qualifier : (•) Maladie  ( ) Congé  ( ) Injustifiée    │
│             ( ) Oubli de pointage → saisir 09:00–17:00 │
│ Motif * [______________]   Pièce [Déposer]             │
│                               [Annuler] [Enregistrer]  │
└────────────────────────────────────────────────────────┘
```

## R4 — Portail salarié (mobile)
```
┌──────────────────────────────┐
│ ⚠ Vous étiez attendue à 13:47│
│  [Pointer maintenant]        │
│  [Signaler un oubli]         │
│  [Je suis absente]           │
└──────────────────────────────┘
```

## R5 — Feuille de temps
Bandeau bloquant : « 1 journée à qualifier avant validation » avec lien vers l'incident ; bouton Valider désactivé.

## R6 — Formulaires
Libellés de champ FR dans toutes les erreurs serveur ; bouton d'envoi désactivé tant qu'un champ requis est vide ;
salariés sans contrat grisés avec « contrat requis » dans « Nouveau créneau ».

## R7 — Réglages temps
Un seul réglage « Tolérance d'arrivée / de départ » (société, surcharge par poste), affiché dans Vue RH et la feuille.

## Limites
Tablette, mode sombre et 50 salariés en grille : vérifiés aux lots 6 / M6.E, **non rejoués** dans cet audit.
