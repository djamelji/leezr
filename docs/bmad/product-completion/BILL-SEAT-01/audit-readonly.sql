-- BILL-SEAT-01 — audit LECTURE SEULE (SELECT uniquement) des modules per_seat actifs.
-- Approximation SQL de la règle canonique EmploymentSituation::countsInWorkforce (active + absent + departing) :
-- ne traite pas la rupture conventionnelle en attente d'homologation (metadata.departure), voir FRAMING.md §2.
-- La commande `php artisan billing:seat-audit` reste la référence (règle PHP exacte, transaction annulée).
-- Aucune écriture, aucune régularisation : à lancer par le propriétaire seulement là où il l'autorise.
SELECT c.id AS company_id, c.name, c.plan_key, pm.`key` AS module_key,
       JSON_UNQUOTE(JSON_EXTRACT(pm.addon_pricing, '$.pricing_model')) AS pricing_model,
       JSON_EXTRACT(pm.addon_pricing, CONCAT('$.pricing_params.included.', COALESCE(c.plan_key, 'starter'))) AS included,
       JSON_EXTRACT(pm.addon_pricing, CONCAT('$.pricing_params.overage_unit_price.', COALESCE(c.plan_key, 'starter'))) AS unit_price,
       (SELECT COUNT(*) FROM workforce_employees e WHERE e.company_id = c.id
          AND e.preparatory_at IS NULL AND e.hire_date <= CURDATE()
          AND (e.termination_date IS NULL OR e.termination_date >= CURDATE())
          AND e.status NOT IN ('inactive')
          AND NOT (e.status = 'terminated' AND (e.termination_date IS NULL OR e.termination_date < CURDATE()))) AS workforce_approx,
       (SELECT COUNT(*) FROM memberships m WHERE m.company_id = c.id) AS memberships_all,
       a.id AS addon_sub_id, a.amount_cents, a.activated_at, a.deactivated_at,
       s.status AS sub_status, s.`interval` AS sub_interval, s.current_period_start, s.current_period_end,
       (SELECT MIN(r.created_at) FROM company_module_activation_reasons r WHERE r.company_id = c.id AND r.module_key = pm.`key`) AS activated_since,
       (SELECT COUNT(*) FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id WHERE i.company_id = c.id AND l.module_key = pm.`key`) AS invoice_lines
FROM companies c
JOIN platform_modules pm ON JSON_UNQUOTE(JSON_EXTRACT(pm.addon_pricing, '$.pricing_model')) = 'per_seat'
JOIN company_module_activation_reasons ar ON ar.company_id = c.id AND ar.module_key = pm.`key`
LEFT JOIN company_addon_subscriptions a ON a.company_id = c.id AND a.module_key = pm.`key`
LEFT JOIN subscriptions s ON s.company_id = c.id AND s.is_current = 1
GROUP BY c.id, pm.`key`, a.id, s.id
ORDER BY c.id, pm.`key`;
