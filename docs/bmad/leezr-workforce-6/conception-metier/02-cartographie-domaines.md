# 02 — Cartographie des domaines métier

## 1. Domaines, agrégats, responsabilités
| Domaine | Agrégats (existants [C] / proposés [P]) | Responsabilité unique | Ne fait PAS |
|---|---|---|---|
| **Référentiel des personnes** | Employee [C], Identité liée [C] | qui est la personne | règles de temps |
| **Contrat et régime** | EmploymentContract [C], Amendment [C], **WorkRegime** [P], **ProfessionalClassification** [P] (catégorie, coefficient), CompensationPlan [C] | à quelles conditions la personne travaille, à quelle date | calculer des heures |
| **Règles applicables** | MarketRuleSet [C], ConventionCollective + Rule [C], CompanyPolicy [C], **CollectiveAgreement** [P] (accord d'entreprise / de branche), **RuleDefinition** [P] (catalogue typé), **RuleResolution** [P] (résultat expliqué) | quelle règle s'applique, avec quelle valeur, d'où elle vient | stocker des faits |
| **Organisation** | Department [C], JobRole [C], WorkLocation [C], **Establishment** [P] (SIRET, rattachement légal si pertinent) | où et dans quel poste | — |
| **Planning** | Shift [C], ScheduleTemplate [C], CoverageRequirement [C], ShiftSwap [C], **Replacement** [P] (lien titulaire ↔ remplaçant, déjà `replaces_shift_id` [C]) | ce qui est prévu | constater |
| **Présence** | TimeEntry [C], Break [C], **Interruption** [P], PresenceIncident [C] | ce qui s'est passé (faits horodatés) | qualifier une absence |
| **Absences** | LeaveType [C], LeaveRequest [C] (heures possibles), LeaveLedger [C], **AbsenceSegment** [P] (part d'une journée) | pourquoi la personne n'a pas travaillé, avec quel droit | effacer un pointage |
| **Journée canonique** | **WorkDay** [P] (vue calculée, persistée à la validation) : segments planifiés, travaillés, absents, manquants, pauses, interruptions | réconcilier prévu / réel / absences sans contradiction | décider |
| **Décisions** | PresenceIncident (status, qualification) [C], LeaveRequest (review) [C], **Decision** [P] (unifiée et tracée) | ce que l'entreprise a décidé, par qui, pourquoi | recalculer des faits |
| **Décompte** | TimesheetPeriod / Line [C], **CountingPeriod** [P] (semaine, cycle, période d'aménagement, mois transport), **Counter** [P] (HS par tranche, complémentaires, contingent, COR, RCR, récupération, modulation, nuit) | combien d'heures de chaque nature, sur la bonne période | payer |
| **Préparation de paie** | PayrollRun [C], **PayrollVariable** [P] (variable datée, source, règle, montant d'heures) | quoi transmettre à la paie | inventer un code ou un taux |
| **Demandes & notifications** | Inbox [C], Notifications [C] | qui doit agir | décider à la place |
| **Reporting** | HrReportService [C], exports [C] | lire les mêmes sources | calculer autrement |
| **Gouvernance** | Market [C], JobDomain presets [C], validations à deux opérateurs [O] | qui peut changer quoi | appliquer |

## 2. Flux principaux (de la règle à la paie)
```
Market (loi datée) ─┐
Convention + avenants (datés) ─┼─► RuleResolver(personne, jour, fait) ─► règles effectives expliquées
Accord d'entreprise / Company ─┘                  ▲
Contrat + avenants + régime + classification ─────┘
                │
Planning (prévu) ──► Présence (faits) ──► Journée canonique ──► Décisions (qualifications)
                │                               │                        │
                └── Absences (droit, solde) ────┘                        ▼
                                          Période de décompte (semaine / cycle / mois transport)
                                                         │
                                       Compteurs (HS tranches, compl., contingent, COR, nuit, dimanche, férié)
                                                         │
                                         Validation / verrou ──► Variables de paie (datées, expliquées)
                                                         │                      │
                                                    Reporting           Export paie / cabinet
```

## 3. Règles d'architecture
1. Les **faits** (pointages, créneaux, absences déclarées) ne sont jamais modifiés par un calcul ; seules des
   **corrections motivées** (événement) les changent.
2. La **journée canonique** est une **lecture** (recalculable) jusqu'à la validation ; à la validation elle est figée
   avec l'empreinte des faits et des versions de règles utilisées (prolonge l'empreinte P0 [C]).
3. Les **compteurs** dépendent de la **période de décompte** du régime, jamais de la période d'une feuille de temps
   (aujourd'hui une semaine coupée par deux feuilles est mal décomptée [C]).
4. Les **montants** (taux appliqués) viennent du moteur de règles ; aucun composant ne porte de taux ni de seuil.
5. Les **décisions** sont des objets : qui, quand, sur quels faits, quelle règle, quel motif ; une décision n'est jamais
   supprimée, elle est remplacée par une nouvelle (cf. incidents P0 [C]).
