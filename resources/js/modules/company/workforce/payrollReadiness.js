export function unresolvedRunAnomalies(anomalies, people) {
  if (!Array.isArray(people))
    return []

  const excluded = new Set(people.filter(person => person.state === 'excluded').map(person => String(person.employee_id)))

  return (anomalies ?? []).filter(issue => issue.employee_id == null || !excluded.has(String(issue.employee_id)))
}

export function needsHoursDecision(person) {
  const hours = person.hours_not_valued

  return !!hours && hours.minutes > 0 && hours.decision?.minutes !== hours.minutes
}
