# Décisions commerciales pour le propriétaire : OD-01, OD-02, OD-05

**Date :** 14/12/2026.

**Origine :** demande de ChatGPT à la clôture de M-E (« consolider les options commerciales »).

**Sources :**
- `docs/bmad/M-E-audit/11-findings-register.md` (R-005, R-006, R-007, OD-01, OD-02, OD-05) ;
- `03-modules-map.md` §4 et §5 ;
- `08a-commercial-checks.md` ;
- `docs/bmad/decision-commerciale-962-h52.md` (note H5.2 du 09/12/2026, qui contient aussi les requêtes PROD en
  lecture seule à lancer par vous).

**Ce que demande cette note :** trois choix. Ils reviennent au propriétaire, parce qu'ils engagent des prix, des
factures et la promesse faite aux clients. Aucun prix n'est proposé ici : seulement les options, leurs conséquences et
une recommandation.

**Rien de ce qui suit n'a été modifié.** Toutes les constatations viennent du clone de recette, qui ne contient que des
sociétés fictives. Aucun paiement réel n'est en jeu.

---

## OD-01 : le « droit historique » de l'ADR-821

**Constat (`08a` CM-03).**
- Sur le clone, la société #5 voit Planning, Congés et Paie marqués « Inclus », car ce sont les modules par défaut de
  son métier.
- Pourtant, deux abonnements d'option sont actifs : Planning à 29,00 € et Congés à 19,00 €.
- Le renouvellement facture ces deux lignes (`RenewalQuote.php:191-195`).
- L'écran dit donc « Inclus » et la facture dit le contraire.
- Sur DEV, c'est un seul cas, fictif, sans paiement.

**Question.** Un module activé et payé avant de devenir « inclus » (le « droit historique ») est-il :

| Lecture | Sens | Conséquence |
|---|---|---|
| 1. Avantage acquis | Le client garde son abonnement et le paie comme convenu | L'écran doit afficher « Souscrit », pas « Inclus » |
| 2. Compatibilité temporaire | L'abonnement s'éteint à une date fixée ; ensuite le module est inclus sans frais | Il faut fixer la date et prévenir les clients concernés |
| 3. Anomalie | Le module était déjà inclus ; l'abonnement n'aurait pas dû exister | Il faut arrêter de facturer ces lignes. Un remboursement éventuel serait un acte financier, soumis à votre accord |

**Recommandation.** Quelle que soit la lecture, l'affichage suit l'abonnement : « Souscrit » dès qu'un abonnement actif
existe. Aucun droit existant n'est retiré automatiquement.

Pour les activations à venir, la lecture 3 évite que le cas se reproduise. Pour l'existant, le choix 1, 2 ou 3 vous
appartient, après la requête PROD en lecture seule de la note H5.2, qui dit combien de sociétés réelles sont
concernées.

**Bloqué tant que ce n'est pas tranché :**
- l'affichage final « Inclus » / « Souscrit » (MF-3) ;
- le montant des renouvellements concernés.

---

## OD-02 : les prix par salarié, affichés mais jamais facturés

**Constat (`08a` CM-01).**
- Le catalogue public et l'écran des modules affichent, pour Workforce et Paie, « N salariés inclus, puis X € ». Par
  exemple, Starter : 5 inclus, puis 3 € et 5 €.
- Le calcul du devis renvoie 0 pour ce modèle (`ModuleQuoteCalculator.php:157`), et rien ne compte les salariés au
  renouvellement.
- Aucune facture ne porte donc ce prix.

**Options :**

| Option | Ce que ça veut dire | Effort | Risque |
|---|---|---|---|
| (a) Facturer réellement par salarié | Compter les salariés à chaque période, et les reporter dans le devis, le renouvellement et la facture | Gros lot (L) : un nouveau calcul de facturation | Élevé : c'est de l'argent. Il faut des tests et une recette complète |
| (b) Passer à un prix forfaitaire | Remplacer le prix par salarié par un montant fixe par module | Petit (S) | Faible. Il faut un montant, que vous seul pouvez fixer |
| (c) Présenter le module comme inclus | Retirer le prix par salarié de l'affichage ; le module reste sans supplément | Petit (S) | Faible, mais c'est un renoncement à ce revenu, à revoir plus tard |

**Recommandation.**
- ChatGPT recommande (a) si le prix par salarié est bien l'offre voulue.
- En attendant, ne plus afficher un prix que l'on ne facture pas : afficher « gratuit pendant le lancement », ou
  retirer le prix de l'affichage. L'ADR-951 dit déjà que « 0 € aujourd'hui ne veut pas dire gratuit pour toujours ».
- Cette mesure d'attente est réversible et n'invente aucun prix.

**Bloqué tant que ce n'est pas tranché :**
- l'affichage du prix de Workforce et de Paie, à l'inscription, dans le catalogue et dans l'aide (MF-3) ;
- toute vente de ces modules avec la promesse actuelle.

---

## OD-05 : le statut commercial de Parrainage, Incidents et Discipline

**Constat (`03` CM-04).**
- Les trois modules sont construits et testés. Discipline est même marqué opérationnel dans le statut de M-D.
- Aucun n'a de prix ni n'est inclus dans un métier.
- Le moteur d'activation les refuse donc à toutes les sociétés (« contacter le service commercial »).
- Ils sont « disponibles » sans que personne puisse les acheter ou les essayer.

**Pour chaque module, trois statuts possibles :**

| Statut | Effet |
|---|---|
| Payant | Un prix d'option, fixé par vous ; activable et facturé comme les autres options |
| Inclus | Ajouté aux modules par défaut d'un métier ou d'un plan, sans supplément |
| Bêta ou interne | Visible seulement des sociétés choisies, ou pas du tout ; ni vendu ni annoncé |

**Recommandation.**
- Donner un statut explicite à chacun, pour que « disponible » veuille dire « achetable ».
- Aucun prix n'est inventé ici.
- Tant que vous n'avez pas fixé de prix, le statut bêta ou interne est le plus honnête : rien n'est promis.

**Bloqué tant que ce n'est pas tranché :** la vente de ces trois modules, et leur mention sur le site et dans l'aide
(MF-3).

---

## Ce qui peut avancer sans ces décisions

La phase A de MF-3 peut commencer sur ce qui ne dépend d'aucun prix :
- une seule autorité commerciale à l'inscription et dans le catalogue public (R-004) : ne plus totaliser des modules
  qui ne seront pas livrés ;
- signaler un refus d'activation au lieu de l'ignorer ;
- retirer des textes les fonctions retirées ou inexistantes.

Les trois décisions ci-dessus ne fixent que l'affichage final des prix et des statuts.
