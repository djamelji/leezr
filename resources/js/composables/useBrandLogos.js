// MF-6 — the platform's logos (Platform › Paramètres › Thème) : one for light backgrounds, one for dark backgrounds.
// null : the text wordmark (always readable). Kept in localStorage so the first frame already shows them.
const KEY = 'leezr-brand-logos'

function initial() {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) || 'null')

    return { light: saved?.light ?? null, dark: saved?.dark ?? null }
  }
  catch {
    return { light: null, dark: null }
  }
}

const logos = ref(initial())

export function useBrandLogos() {
  return logos
}

export function setBrandLogos(value) {
  if (!value || typeof value !== 'object')
    return
  logos.value = { light: value.light ?? null, dark: value.dark ?? null }
  try {
    localStorage.setItem(KEY, JSON.stringify(logos.value))
  }
  catch {
    // private mode : the logos still apply for this visit
  }
}
