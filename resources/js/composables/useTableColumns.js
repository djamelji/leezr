// Leezr 2027 — table columns with a PRIORITY, for every data table (owner refusal : squeezed columns, dates on four
// lines). A table never compresses all its columns : it gives up the secondary ones according to ITS OWN width
// (container query on the table, not the viewport), and their content folds under the primary cell.
//   priority 1 (default) : always shown
//   priority 2           : hidden when the table is narrower than 1000 px
//   priority 3           : hidden when the table is narrower than 1300 px
// Short columns (status, dates, counts) do not wrap : `nowrap` defaults to true except on the primary column.
// In the primary cell, `<span class="lz-fold lz-fold--p2">…</span>` shows what a hidden priority-2 column carried.
// Styles : resources/styles/leezr/_identity.scss (« Tables »).
export const prioritizedColumns = (headers, { primary = headers[0]?.key } = {}) => headers.map(h => {
  const p = h.priority || 1
  const cls = `lz-col lz-col--p${p}`

  return {
    nowrap: h.key !== primary,
    ...h,
    headerProps: { ...(h.headerProps || {}), class: [h.headerProps?.class, cls].filter(Boolean).join(' ') },
    cellProps: { ...(h.cellProps || {}), class: [h.cellProps?.class, cls, h.key === primary ? 'lz-col--primary' : ''].filter(Boolean).join(' ') },
  }
})
