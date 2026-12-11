// ADR-963 addendum 3 — readable sizes in the user's language (Ko/Mo/Go in French, KB/MB/GB in English) through the
// platform's Intl unit formatting ; the bytes themselves always come from the server's canonical counters.
const UNITS = [['gigabyte', 1024 ** 3], ['megabyte', 1024 ** 2], ['kilobyte', 1024]]

export const useByteFormat = () => {
  const { locale } = useI18n()

  const formatBytes = bytes => {
    const n = Number(bytes) || 0
    const [unit, divisor] = UNITS.find(([, d]) => n >= d) ?? ['byte', 1]

    return new Intl.NumberFormat(locale.value, {
      style: 'unit',
      unit,
      unitDisplay: 'short',
      maximumFractionDigits: unit === 'gigabyte' ? 2 : unit === 'byte' ? 0 : 1,
    }).format(n / divisor)
  }

  return { formatBytes }
}
