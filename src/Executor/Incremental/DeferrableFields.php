<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Language\AST\FieldNode;

/**
 * The fields of a selection set by response name, and the `@defer` directives found while collecting them.
 *
 * @extends \ArrayObject<string, \ArrayObject<int, FieldNode>>
 */
class DeferrableFields extends \ArrayObject
{
    /** @var list<DeferUsage> */
    public array $newDeferUsages = [];

    public bool $hasDeferredNodes = false;

    /** @var array<string, array<int, true>> Object ids of the `@defer` directives by fragment name, 0 if not deferred */
    protected array $visitedFragments = [];

    public function add(string $responseName, FieldNode $node, ?DeferUsage $deferUsage): void
    {
        $fieldNodes = $this[$responseName] ?? null;
        if (! $fieldNodes instanceof DeferrableFieldNodes) {
            $this[$responseName] = $fieldNodes = new DeferrableFieldNodes();
        }

        $fieldNodes->add($node, $deferUsage);
        $this->hasDeferredNodes = $this->hasDeferredNodes || $deferUsage !== null;
    }

    /** Returns false if the fragment adds nothing new, because its fields were already collected. */
    public function visitFragment(string $name, ?DeferUsage $deferUsage): bool
    {
        $id = $deferUsage === null
            ? 0
            : spl_object_id($deferUsage->directive);

        if (isset($this->visitedFragments[$name][0]) || isset($this->visitedFragments[$name][$id])) {
            return false;
        }

        $this->visitedFragments[$name][$id] = true;

        return true;
    }
}
