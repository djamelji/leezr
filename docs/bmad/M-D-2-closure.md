# M-D.2: closure and remaining commercial limitations (2026-12-14)

**Scope delivered (DEV):** DSN late answers and uncertain transmissions, benefits in kind, RTT end of period, DPAE as a
manual formality, and the antivirus fix for the proofs those features accept. No real transmission, no PROD access,
no legal value introduced. ChatGPT validated the four scopes and the arbitrations A, B and C on 2026-12-14.

## 1. Delivered

| Scope | Commits | What a company can do now |
|---|---|---|
| DSN | dc968740, d216af81 | See every answer of the organisation (late ones included) in an append-only history; establish the outcome of an uncertain transmission with a decision, an explanation and an analysed proof (audited, final). |
| Benefits in kind | d038a08c, 8500946d | Enter benefits by contract amendment, each with the three facts it states (in kind / cash, subject to contributions, taxable); they reach the amendment document, the contract situation and the payroll snapshot. |
| RTT end of period | f365432b | State what its agreement carries into the next calendar year and until which month; closing applies only that statement. |
| DPAE | 7608ea39 | Record, in the hiring file, the DPAE made on the organisation's service: date, reference, analysed proof, author; corrections explained, never overwritten. |
| Antivirus | d216af81 | DPAE and DSN resolution proofs go through the existing antivirus pipeline (quarantine, analysis, refusal of infected files and failed analyses). |

## 2. Remaining limitations (to state to a customer, not defects)

1. **DSN and benefits in kind.** The DSN export is refused for a payroll containing a non-zero benefit, until the DSN
   mapping of benefits is validated (arbitration A, V1). A company with benefits in kind cannot file its DSN through Leezr.
2. **Benefits valuation.** The amount is the company's own input. Leezr does not compute any regulatory valuation
   (vehicle, housing, meals scales) until validated rules exist.
3. **Benefits per payroll run.** Benefits are entered per contract (by amendment), not as a one-off payroll variable.
4. **RTT reference period.** Calendar year only (arbitration B, V1). This is a product limitation, not a regulatory rule:
   an agreement with a shifted period (for example June to May) is not supported yet.
5. **Paid leave closing.** Still refused while the Market rules for the reference period and carry-over are not
   validated. Only agreement types (RTT…) can be closed, on the company's statement.
6. **DPAE.** Manual only: Leezr neither transmits it nor receives the organisation's acknowledgement. No API (owner
   decision). No "not applicable" status: a hire without DPAE simply shows "no DPAE recorded" (payroll never blocked).
7. **Proof uploads need an antivirus engine.** With no engine configured (driver `none`, the fail-closed default), DPAE
   and DSN resolution proofs cannot be uploaded and the screens say so. The production environment needs ClamAV (or
   another supported engine) for these features; the simulated engine is refused in production.
   DEV had no `DOCUMENT_SCANNER` at the 5.0 preflight (ADR record, `04-decisions.md`): on DEV these uploads show as
   unavailable, like expense receipts. Installing ClamAV on a server is an owner / infra action.
8. **Proofs recorded before the antivirus fix** (DEV only, before d216af81) are kept but never downloaded, exported or
   used as the basis of a decision. A DSN outcome resting on such a proof has to be established again.
9. **DSN generally.** Real sending stays switched off; the 22 references still need validation (unchanged by M-D.2).

## 3. Proof

- Full SQLite suite and MariaDB runs for the M-D.2 tests; JS tests; lint without new errors.
- Browser recipes on a marked recipe clone (fictitious data): DSN, benefits, RTT, DPAE, and antivirus with and without
  an engine. Captures in `docs/bmad/final-recipe/md2-*.png`.
