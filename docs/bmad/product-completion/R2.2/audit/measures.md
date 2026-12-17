| measure (all audited screens, FR light+dark, EN, AR) | before | after |
|---|---|---|
| screens | 118 | 118 |
| text on gradients measured | 140 | 140 |
| unmeasurable | 0 | 0 |
| overflow items | 34 | 16 |
| page scroll-x screens | 0 | 0 |
| hovered texts | 462 | 444 |
| hover fails | 0 | 0 |
| focus stops | 250 | 250 |
| focus without visible indicator / ring < 3:1 | 0 | 0 |
| scale roles measured | 326 | 358 |
| scale roles off-step | 8 | 44 |
| text<min | 2 | 0 |

New overflow items after vs before : 0

Remaining text failures (after):

Type scale, measured vs expected (after, union over screens):
| role | viewport | expected | measured (size/weight × elements) |
|---|---|---|---|
| banner title | desktop | 28/600 | 28/600 ×56 |
| banner title | phone | 24/600 | 24/600 ×38 |
| body | desktop | 14/400 | 14/400 ×18 |
| body | phone | 15/400 | 15/400 ×18 |
| buttons | desktop | 14/500 | 14/500 ×106 |
| buttons | phone | 14/500 | 14/500 ×68 |
| captions | desktop | 12/400 | 12/400 ×38, 12/700 ×14 ⚠ |
| captions | phone | 12/400 | 12/400 ×4, 12/700 ×2 ⚠ |
| logo | desktop | 34/700 | 46/700 ×36 ⚠ |
| logo | phone | 26/700 | 26/700 ×36 |
| main KPI | desktop | 36/600 | 36/600 ×8 |
| page title | desktop | 32/600 | 32/600 ×18 |
| page title | phone | 26/600 | 26/600 ×18 |
| section title | desktop | 20/600 | 20/600 ×2 |
| section title | phone | 20/600 | 20/600 ×2 |

Arabic RTL families : {'Leezr Wordmark': 36, 'Inter': 896} ; dir = {None}

| screen | R2.1 rail w / entry h | R2.2 rail w / entry h | R2.1 topbar h | R2.2 topbar h | R2.1 page x / w | R2.2 page x / w | R2.2 tabbar entries | scroll-x b/a |
|---|---|---|---|---|---|---|---|---|
| home-2560 | 260 / [38] | 260 / [46] | 54 | 73 | 284 / 2252 | 300 / 1600 | — | 0 / 0 |
| home-1920 | 260 / [38] | 260 / [46] | 54 | 73 | 284 / 1612 | 300 / 1580 | — | 0 / 0 |
| home-1440 | 260 / [38] | 260 / [46] | 54 | 73 | 284 / 1132 | 300 / 1100 | — | 0 / 0 |
| home-1024 | — | — | 54 | 65 | 24 / 976 | 28 / 968 | — | 0 / 0 |
| home-390 | — | — | 54 | 61 | 16 / 358 | 16 / 358 | Accueil, Équipe, Planning & temps, Documents, Plus | 0 / 0 |
| table-2560 | 260 / [38] | 260 / [44, 46] | 54 | 73 | 284 / 2252 | 300 / 1600 | — | 0 / 0 |
| table-1920 | 260 / [38] | 260 / [44, 46] | 54 | 73 | 284 / 1612 | 300 / 1580 | — | 0 / 0 |
| table-1440 | 260 / [38] | 260 / [44, 46] | 54 | 73 | 284 / 1132 | 300 / 1100 | — | 0 / 0 |
| platform-1440 | 260 / [38] | 260 / [46] | 54 | 73 | 284 / 1132 | 300 / 1100 | — | 0 / 0 |
| platform-390 | — | — | 54 | 61 | 16 / 358 | 16 / 358 | Tableau de bord, Messagerie, Live Cockpit, Entreprises, Plus | 0 / 0 |
| employee-1440 | 260 / [38] | 260 / [46] | 54 | 73 | 284 / 1132 | 300 / 1100 | — | 0 / 0 |
| employee-390 | — | — | 54 | 61 | 16 / 358 | 16 / 358 | Accueil, Temps & pointages, Mon espace | 0 / 0 |

Rotating suggestion (after): {"light": {"frames": 40, "measured": 80, "min": 4.98, "fails": 0}, "dark": {"frames": 40, "measured": 80, "min": 6.63, "fails": 0}}
Rotating suggestion (before): {"light": {"frames": 40, "measured": 80, "min": 1, "fails": 6}, "dark": {"frames": 40, "measured": 80, "min": 1, "fails": 6}}
