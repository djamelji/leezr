// MF-1 — undefined-identifier gate (M-E J-01: `can` used but never declared left Planning blank for every profile).
// Deliberately minimal: only `no-undef`, so CI can enforce it without inheriting the style debt of `.eslintrc.cjs`.
// Auto-imported composables and Vue APIs are known through the generated `.eslintrc-auto-import.json`: when a new
// composable becomes auto-imported, commit the regenerated file, otherwise this gate reports it as undefined.
module.exports = {
  root: true,
  env: { browser: true, es2021: true, 'vue/setup-compiler-macros': true },
  extends: ['./.eslintrc-auto-import.json'],
  parser: 'vue-eslint-parser',
  parserOptions: { ecmaVersion: 13, sourceType: 'module' },
  plugins: ['vue'],
  ignorePatterns: ['resources/js/plugins/iconify/*.js', 'node_modules', 'dist', '*.d.ts', 'vendor', '*.json'],
  rules: { 'no-undef': 'error' },
}
