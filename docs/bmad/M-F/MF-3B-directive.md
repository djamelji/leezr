# MF-3B — Refonte des interfaces commerciales (GO ChatGPT, 2026-12-15)

MF-3A est accepté sous réserve de la CI finale. Suivre la qualification distante sans interrompre MF-3B.

Périmètre :
- PUBLIC : landing, tarifs, inscription.
- COMPANY :
  - catalogue des modules ;
  - abonnement ;
  - factures et transactions ;
  - prochaines échéances ;
  - parcours d'activation et de désactivation.
- PLATFORM :
  - gestion des plans ;
  - configuration commerciale des modules ;
  - tarifs ;
  - administration des abonnements ;
  - facturation et supervision financière.

La refonte des JobDomains (MF-4) n'est pas anticipée.

Exigences :
- Repenser chaque interface selon son objectif réel : reconstruire, fusionner, hiérarchiser. Expérience SaaS premium.
- Vuexy Full, composants et presets existants. Modern Web Guidance.
- Garder les décisions propriétaires : le bouton Paramètres dans l'en-tête de Facturation Platform, l'onglet Configuration réservé aux coupons.
- Registre des 243 surfaces avec une décision explicite pour chacune. Pas de nouvel audit global.

Livraison, pour chaque interface :
- URL DEV ;
- capture avant et capture après ;
- changements fonctionnels et visuels ;
- preuve navigateur.

Interdits : tarif inventé, droit historique modifié, intervention PROD, nouveau moteur Billing.

« Une CI verte ne suffira plus à valider une mission de refonte. »
