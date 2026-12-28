<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Language\AST\FieldNode;

/**
 * The nodes of one response field, and the `@defer` each of them was selected under.
 *
 * @extends \ArrayObject<int, FieldNode>
 */
class DeferrableFieldNodes extends \ArrayObject
{
    /** @var list<DeferUsage|null> */
    public array $deferUsages = [];

    public function add(FieldNode $node, ?DeferUsage $deferUsage): void
    {
        $this->append($node);
        $this->deferUsages[] = $deferUsage;
    }

    /**
     * The deferred fragments that wait for this field, empty if it is also selected without `@defer`.
     *
     * Fragments nested in another one of them are left out, since the outer fragment delivers the field first.
     *
     * @return array<int, DeferUsage> Keyed by object id
     */
    public function owners(): array
    {
        $owners = [];
        foreach ($this->deferUsages as $deferUsage) {
            if ($deferUsage === null) {
                return [];
            }

            $owners[spl_object_id($deferUsage)] = $deferUsage;
        }

        $outermost = $owners;
        foreach ($owners as $id => $deferUsage) {
            for ($parent = $deferUsage->parent; $parent !== null; $parent = $parent->parent) {
                if (isset($owners[spl_object_id($parent)])) {
                    unset($outermost[$id]);
                    break;
                }
            }
        }

        return $outermost;
    }
}
