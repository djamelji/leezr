# Inter — interface font of LEEZR ONE (R2.1)

| | |
|---|---|
| Family | Inter (variable, weight axis 100–900, optical size axis) |
| Version | 4.1 |
| Source | https://github.com/rsms/inter/releases/tag/v4.1 — asset `Inter-4.1.zip` |
| Archive sha256 | `9883fdd4a49d4fb66bd8177ba6625ef9a64aa45899767dde3d36aa425756b11e` |
| Licence | SIL Open Font License 1.1 (`LICENSE.txt`, copied unchanged from the archive) |
| Import authorised by | the owner, 2026-12-16 (R2.1) |

| File (copied unchanged, not subset) | Bytes | sha256 |
|---|---|---|
| `InterVariable.woff2` | 352240 | `693b77d4f32ee9b8bfc995589b5fad5e99adf2832738661f5402f9978429a8e3` |
| `InterVariable-Italic.woff2` | 387976 | `e564f652916db6c139570fefb9524a77c4d48f30c92928de9db19b6b5c7a262a` |
| `LICENSE.txt` | 4380 | `262481e844521b326f5ecd053e59b98c8b2da78c8ee1bdbb6e8174305e54935a` |

## How it is served

- Bundled local family of the existing Typography setting (`app/Core/Typography/BundledFontFamilies.php`): no CDN,
  no Google Fonts. Vite copies the files into `public/build/assets/` with a content hash (immutable cache);
  `resources/js/main.js` references them with `import.meta.glob` so they are in the build manifest.
- `@font-face` with `font-weight: 100 900` (one variable file per style) and `font-display: swap`; the upright file is
  preloaded (`resources/views/application.blade.php`), the italic one is loaded only when italic text is shown.
- Inter is the interface font **only when the platform has not chosen a family** (Platform › Paramètres ›
  Typographie, source « local », no family selected) or when the platform selects « Inter ». A saved choice (Google
  Poppins, an uploaded family) is never overwritten.
- If the files are absent (or not built), the resolver returns no family and the interface falls back to the system
  stack — nothing breaks.

## Not subset

The upright file covers latin and latin-ext (and Greek / Cyrillic) in one variable file. Subsetting
(`pyftsubset … --unicodes=U+0000-024F,U+1E00-1EFF,U+2000-206F,U+20AC,…`) would bring the upright file to about
130 KB, but needs fonttools, which is not installed here (no installation without authorisation). If it is done
later: keep the original hashes above, record the command and the new hashes in this file, and add `unicode-range`
to the faces in `BundledFontFamilies`.

## Logo

The wordmark « leezr. » stays in **Poppins 700** (`resources/fonts/poppins/poppins-700.ttf`, family
`Leezr Wordmark`, `resources/styles/leezr/_foundation.scss`); Inter is never applied to it.
