// MF-5 — the fields of a document with their readable names (given by the server, lang/*/documentFields.php), grouped ; technical or raw variants (unformatted
// dates, engine version) are not offered — the formatted one is. The server's schema stays the authority on WHICH
// fields exist (and hides pay fields without the right).
const HIDDEN = new Set(['resolver_version', 'today', 'contract.contract_type', 'employee.hire_date', 'contract.start_date', 'contract.end_date', 'contract.probation_end_date', 'company.slug'])

const GROUPS = new Set(['company', 'employee', 'contract', 'compensation', 'function', 'amendment', 'today'])

export function fieldCatalogue(schema, t) {
  // hidden ones stay known (a template may use them : the chip still has its name), they are just not offered
  return (schema || []).filter(v => v?.key).map(v => {
    const root = v.key.startsWith('today') ? 'today' : v.key.split('.')[0]

    return {
      key: v.key,
      label: v.label,
      hidden: HIDDEN.has(v.key),
      group: GROUPS.has(root) ? t(`docEditor.groups.${root}`) : t('docEditor.fieldsOther'),
    }
  })
}
