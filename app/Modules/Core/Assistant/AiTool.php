<?php

namespace App\Modules\Core\Assistant;

/**
 * ADR-872 — a typed business tool declared by a module (never SQL, never a private route).
 * level 1 = read (as the user), 2 = prepare a DRAFT (applied by a human), 3 = repetitive non-sensitive action, only
 * inside a standing order. `permission` = company permission the acting user must hold (null = self-service);
 * `module` = must be active; `sensitive` tools can never be level 3 (enforced by the registry, not by a prompt).
 */
final class AiTool
{
    /** @param callable(\Illuminate\Http\Request, array): array $handler */
    public function __construct(
        public readonly string $name,
        public readonly int $level,
        public readonly ?string $permission,
        public readonly string $module,
        public readonly string $description,
        public readonly array $args,
        public $handler,
        public readonly bool $sensitive = false,
    ) {}
}
