-- MF-6 / Billing — READ-ONLY detection of companies affected by the historical checkout_pending rights leak.
-- Before a5e1994c, a paid signup whose payment provider failed created the company (plan_key = the paid plan) WITHOUT
-- any subscription : no subscription reads as an implicit free plan, so business access was full without payment.
-- This query only reads. It changes nothing ; any regularisation is the owner's decision, case by case.

SELECT c.id, c.name, c.plan_key, c.status, c.created_at,
       p.price_monthly, p.price_yearly, p.trial_days
FROM companies c
JOIN plans p ON p.`key` = c.plan_key
WHERE (p.price_monthly > 0 OR p.price_yearly > 0)                      -- a paid plan …
  AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.company_id = c.id) -- … and never any subscription …
  AND EXISTS (SELECT 1 FROM registration_funnel_events f                    -- … created by a public signup
              WHERE f.company_id = c.id AND f.step = 'completed')
ORDER BY c.created_at;

-- Without the last condition, the list also shows companies created by the Platform or by seeders (another path,
-- not this leak) : useful context, not the leak.
