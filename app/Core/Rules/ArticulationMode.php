<?php

namespace App\Core\Rules;

/**
 * C1 (ADR-907, doc 13 §2) — how the layers of a rule combine. Pure mechanics : no value, no country, no trade.
 * The mode is carried by the dated rule VERSION of a Market (D46 : the legal force of a rule depends on the country),
 * per value key, e.g. {"amount": {"mode": "ceiling"}}. A version without an articulation keeps the behaviour coded
 * in the resolver (« legacy », shown as such and to be reviewed).
 *
 *  public_order     the Market value only ; any other layer is ignored and reported as a conflict
 *  supplementary    an applicable (validated) convention value if any, else the Market value ; a unilateral Company
 *                   setting never replaces it (it would need an agreement)
 *  floor            the most protective value among the present layers, never below the Market value (higher = better)
 *  ceiling          the most protective value, never above the Market value (lower = better)
 *  branch_locked    the convention value ; the Company may only do better (direction `favourable`)
 *  company_primacy  a company agreement if any, else the convention, else the Market (a unilateral setting is not an
 *                   agreement : ignored and reported)
 *  company_config   the Company's choice within the bounds of the upper layers ; the Market value is the default
 *  contract_favour  a more favourable value only (direction `favourable`), the Market value otherwise
 */
final class ArticulationMode
{
    public const PUBLIC_ORDER = 'public_order';
    public const SUPPLEMENTARY = 'supplementary';
    public const FLOOR = 'floor';
    public const CEILING = 'ceiling';
    public const BRANCH_LOCKED = 'branch_locked';
    public const COMPANY_PRIMACY = 'company_primacy';
    public const COMPANY_CONFIG = 'company_config';
    public const CONTRACT_FAVOUR = 'contract_favour';

    public const ALL = [self::PUBLIC_ORDER, self::SUPPLEMENTARY, self::FLOOR, self::CEILING, self::BRANCH_LOCKED,
        self::COMPANY_PRIMACY, self::COMPANY_CONFIG, self::CONTRACT_FAVOUR];

    /** Modes that need a direction to say which value is « more favourable ». */
    public const NEED_DIRECTION = [self::BRANCH_LOCKED, self::CONTRACT_FAVOUR];

    /** The historical resolver natures, expressed as modes (for display : « legacy, to review »). */
    public const FROM_NATURE = ['fixed_legal' => self::PUBLIC_ORDER, 'legal_min' => self::FLOOR, 'legal_max' => self::CEILING, 'config' => self::COMPANY_CONFIG];

    /** Validate an articulation map against the value keys of the rule ; returns the normalised map or throws. */
    public static function normalise(?array $articulation, array $valueKeys): ?array
    {
        if ($articulation === null || $articulation === []) {
            return null;
        }
        $out = [];
        foreach ($articulation as $key => $spec) {
            if (! in_array($key, $valueKeys, true)) {
                throw new \InvalidArgumentException(__('market_rules.articulation_unknown_key', ['key' => $key]));
            }
            $mode = is_array($spec) ? ($spec['mode'] ?? null) : $spec;
            if (! in_array($mode, self::ALL, true)) {
                throw new \InvalidArgumentException(__('market_rules.articulation_unknown_mode', ['mode' => (string) $mode]));
            }
            $dir = is_array($spec) ? ($spec['favourable'] ?? null) : null;
            if (in_array($mode, self::NEED_DIRECTION, true) && ! in_array($dir, ['higher', 'lower'], true)) {
                throw new \InvalidArgumentException(__('market_rules.articulation_needs_direction', ['key' => $key]));
            }
            $out[$key] = array_filter(['mode' => $mode, 'favourable' => $dir], fn ($v) => $v !== null);
        }

        return $out;
    }
}
