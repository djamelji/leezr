<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Commande de planning RÉVERSIBLE (Smart Planning Lot 4B.3-B, ADR-722).
 * Historique distinct de l'audit permanent ; alimente annuler/rétablir (commandes inverses serveur).
 */
class PlanningOperation extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_planning_operations';

    const STATUS_ACTIVE = 'active';
    const STATUS_UNDONE = 'undone';

    // Types « création » : annuler = supprimer les brouillons créés ; rétablir = réexécuter l'intention.
    const CREATED_TYPES = ['create_shift', 'duplicate', 'copy', 'copy_week', 'bulk_template', 'apply_week_template', 'repeat_week_template'];
    const TYPE_MOVE = 'move_shift';

    protected $fillable = [
        'company_id', 'user_id', 'type', 'created_shift_ids', 'move_payload', 'intent', 'status', 'undone_at', 'redone_at',
    ];

    protected $casts = [
        'created_shift_ids' => 'array',
        'move_payload' => 'array',
        'intent' => 'array',
        'undone_at' => 'datetime',
        'redone_at' => 'datetime',
    ];

    public function isCreateType(): bool
    {
        return in_array($this->type, self::CREATED_TYPES, true);
    }

    /**
     * ADR-962.15 — every person the operation touches (source AND target) : the people named by its intent and its
     * move (any `…employee_id` key), the owners of the shifts it names (`…shift_id`) and of the shifts it created.
     * Undo / redo re-check the CURRENT planning perimeter on them (a perimeter may have shrunk since).
     *
     * @return list<int>
     */
    public function affectedEmployeeIds(): array
    {
        $people = [];
        $shifts = (array) ($this->created_shift_ids ?? []);
        $walk = function ($node) use (&$walk, &$people, &$shifts): void {
            foreach ((array) $node as $key => $value) {
                if (is_array($value)) {
                    $walk($value);
                } elseif (is_numeric($value) && is_string($key) && str_ends_with($key, 'employee_id')) {
                    $people[] = (int) $value;
                } elseif (is_numeric($value) && is_string($key) && str_ends_with($key, 'shift_id')) {
                    $shifts[] = (int) $value;
                }
            }
        };
        $walk([$this->intent ?? [], $this->move_payload ?? []]);
        if ($shifts !== []) {
            $people = array_merge($people, Shift::withoutGlobalScopes()->where('company_id', $this->company_id)->whereIn('id', $shifts)->pluck('employee_id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($people));
    }
}
