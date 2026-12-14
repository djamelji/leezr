# M-E.2: J-02 to J-04, checked and consolidated (ChatGPT request)

The checks below were done on the code at `ce33f563` and on the recipe clone `leezr_recipe_md1`. Each finding separates
what is demonstrated from what is a hypothesis.

## J-02: the employee cannot save their own profile (P1, confirmed: requirement deadlock)

**Fact, browser** (`08c-journeys.md` J-02): changing only the phone number gives `PUT /api/profile 422`, because the
licence fields and vehicle type are required.

**Fact, code.** Two rules contradict each other on the same request.

1. Validation of the self profile makes every required field mandatory.
   - `UpdateProfileRequest.php:31-40` merges `FieldValidationService::rules(SCOPE_COMPANY_USER, company, market)`.
   - That call applies the mandatory context to every activated field (`FieldValidationService.php:21-61`), whoever
     owns the field.
2. The writer refuses, in the self context, every field that is not owned by the person.
   - `PersonFieldWriter.php:144-146`: `! $person && $context === CONTEXT_SELF` returns `fields.hr_only`.
   - `vehicle_type` and the licence fields are company/HR-owned on this JobDomain.

**Consequence.** A field that is both required and HR-owned makes the self profile impossible to save, for **every**
employee of a company where such a field is activated as required. The logistics preset does this with the driving
fields. Nothing is written, and no integrity is at stake, since the server refuses HR fields.

**Classification:**
- not a legitimate business refusal;
- a configuration-to-validation incoherence in the generic field engine;
- **P1**, a blocking journey.

**Recommendation (M-F):** the self validation applies « required » only to the fields the person owns (the same
ownership test as the writer). HR-owned required fields are reported to HR as missing, never demanded from the
employee.

## J-03: the employee cannot request leave on the clone (legitimate refusals plus interface anomalies)

**Fact.** Two successive refusals: `POST /api/workforce/me/leaves 422`.

1. « Ce collaborateur n'a pas de contrat en cours : enregistrez d'abord son contrat. »
   - **Legitimate business refusal**: no current contract, no leave right.
   - The employee record `salarie@leezr.test` had no contract on the clone, which is a recipe data configuration.
   - **Interface anomaly:** the message is written for an administrator and shown to the employee.
2. « Solde insuffisant : 0 jour(s) disponible(s) ».
   - **Legitimate business refusal.** The contract created during the recipe was backdated to 2026-01-01, and accrual
     is monthly.
   - `AccrueLeaveCommand.php:19-45` credits only the month just ended, never a past month automatically (ADR-910 R5,
     ADR-965.1: missing months go to HR « to regularise »).
   - The ledger shows employee 1237 has 0 accrual rows, while employees 1, 2 and 3 have theirs (accruals dated
     2027-01-20 on the clone).

**Interface anomalies (P2):**
- The form is offered, and « Envoyer la demande » stays enabled, when the employee has no contract or no balance.
- « Solde insuffisant » is shown before any date is chosen.
- Only « Congés payés » and « RTT » are offered. Whether a non-deducted type (unpaid leave, sickness) belongs in self
  service is a **product decision**.

**Question for the owner (hypothesis, not an anomaly):** when HR records a contract backdated by several months,
should Leezr prompt for the opening balance or a « to regularise » entry for that employee? Today nothing is credited
and nothing is asked, as designed.

**Classification:** no engine anomaly; **P2** interface and workflow.

## J-04: « 1 demande vous attend dans votre espace » (corrected: reachable, but not discoverable)

**Correction of `08c-journeys.md`.** The journeys report said the profiles concerned have no « Mon espace » entry.

**Fact, server.** For consultation and manager, `NavBuilder::forCompany` returns `my-space` in the group
`personal_menu` (placement `menu`), and for the employee in `personal` (placement `nav`).
- `NavBuilder.php:104-117`: a person who has management or other entries gets personal items in the **avatar menu**.
- `PersonalSpaceReadModel.php:38-54`: `personal_space` is true as soon as documents are active.

**Fact, browser** (consultation): the avatar menu shows `avatar-menu-my-space = « Mon espace »` and
`avatar-menu-account-settings = « Mon compte »`. The request **is reachable**.

**Remaining anomaly, P2 (discoverability).**
- The home sentence names « votre espace » but is not a link, and the entry sits only in the avatar menu.
- A manager or reader with a pending request (an overdue identity card for consultation) has no visible path from the
  message.

**Processing permissions and canonical destination (ChatGPT request).**
- The request is the person's own document request, processed in « Mon espace › Documents », which is its canonical
  destination.
- No company permission is needed to answer one's own request. The read model gives the capability from active
  documents, whatever the role.

**Recommendation (M-F):** the home sentence becomes a link to the canonical destination (`company-my-space-tab`, tab
of the request).

## Recipe environment note (not a product finding)

The clone's frozen clock (`RECIPE_CLOCK_FILE`) also freezes rate-limiter expirations. Route throttles therefore never
expire there; this is the source of the repeated 429s in recipe runs. They are cleared by deleting the clone's
`route:` and `auth-login` cache keys before a run.
