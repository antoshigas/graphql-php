<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Language\AST\DirectiveNode;

/**
 * An active `@defer` directive in the operation.
 *
 * It has one delivery group for each response position of its fragment, for example one for each item of a list.
 */
class DeferUsage
{
    public DirectiveNode $directive;

    public ?string $label;

    /** The closest `@defer` around this one. */
    public ?DeferUsage $parent;

    /** @var array<string, DeliveryGroup> Keyed by the path of the group */
    public array $deliveryGroups = [];

    public function __construct(DirectiveNode $directive, ?string $label, ?DeferUsage $parent)
    {
        $this->directive = $directive;
        $this->label = $label;
        $this->parent = $parent;
    }
}
