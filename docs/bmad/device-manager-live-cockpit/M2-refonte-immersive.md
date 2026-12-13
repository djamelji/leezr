# Mission 2 — Immersive redesign of the Command Center (ChatGPT GO, 2026-12-13)

Owner reference (animated mock-up, fictitious data): shared ChatGPT conversation t_6b1e16f8… (seen by CC2):
- full-screen scenes rotating every 5 s with a crossfade;
- KPI scene;
- 30-day area chart drawn progressively;
- "+1 CLIENT" scene with confetti and a medallion, which interrupts the rotation;
- footer showing systems status, 01/05 and a progress bar.

## Publication
LC-4 and LC-5 are published without delay. Redesign commits are kept separate.

## Requirements
- **Surface and look:**
  - use the full surface;
  - deep night-blue background, subtle gradients, depth;
  - premium typography, large figures, strong hierarchy, controlled glows;
  - grids adapt to the number of indicators, with no unjustified empty space and no overflow on mobile.
- **Animations:**
  - smooth transitions between scenes;
  - progressive counters;
  - animated curves and surfaces, trend transitions, a smooth progress bar;
  - configurable rotation;
  - updated values never restart the animations needlessly.
  - Native APIs with a Safari/Android fallback. Modern Web Guidance is MANDATORY.
- **Trends scene:**
  - real authorised series only;
  - smoothed curves and gradient surfaces;
  - explicit values, periods and units;
  - never turn a monthly series into a fictitious daily one;
  - never mix currencies;
  - show a variation only when a real, consistent comparison exists.
- **Immersive celebrations:**
  - full-screen scenes for a new company, a confirmed payment, and other positive business events already supported and authorised;
  - they interrupt the rotation, then resume the previous scene;
  - medallion, confetti, glows, text and counters;
  - amounts and totals from real data only;
  - no extra nominative data without authorisation (exposed screens);
  - bursts: a bounded queue, compatible events grouped, no duplicates;
  - never during a catch-up or a resync;
  - respect profiles, capabilities, night mode, sounds, disabled animations and prefers-reduced-motion.

## Architecture (unchanged)
Device Manager, remote configuration, profiles, permissions, RecentStepUp, event journal, Reverb, polling and PWA stay as they are. No new module. No simulation buttons on DEV/PROD.

## Performance
Efficient animations, few layout recalculations. Test long sessions. Keep the latency targets.

## Mandatory visual recipe
- Captures of each scene: TV 1920×1080, desktop, tablet, iPhone portrait and landscape.
- Videos:
  - a full rotation;
  - a real test sign-up;
  - a real test payment;
  - resuming after a celebration.
- A comparison with the mock-up.
- Events come from real transactions in an isolated recipe environment.

## Governance
Starts right after LC-4/LC-5, inside Mission 2. The owner validates the visual result before graphic closure. No PROD.
