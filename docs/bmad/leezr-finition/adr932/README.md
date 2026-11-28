# ADR-932 — Configurateur JobDomain sur données locales réelles

- Cause : catalogue local vide (2 conventions dont 1 fictive), un seul NAF jamais observé (annuaire désactivé), candidates issues UNIQUEMENT des observations DSN, centre vide sans convention.
- Correctif : catalogue officiel KALI (champ d'application cité), libellés INSEE, provenance des candidates, aperçu national par défaut, sources manquantes visibles, veille launchd locale.
- Données leezr : 287 conventions (285 importées inactives), 2 939 articles IDCC 16, 147 dispositions toutes « à vérifier », 60 règles pays « à vérifier », 0 validation, sociétés intactes ; sauvegarde `storage/app/backups/`.
- Veille : `com.leezr.conventions-watch` (launchd, 6 h) — désinstallation : `launchctl bootout gui/$(id -u)/com.leezr.conventions-watch`.
- Captures : `captures/`.
