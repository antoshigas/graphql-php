<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

/**
 * Splits the fields of a selection set into those to execute now, and those to execute later.
 *
 * Fields that wait for the same fragments are executed together, so that every field is executed only once.
 */
class ExecutionPlan
{
    public DeferrableFields $fields;

    /** @var array<string, array{owners: array<int, DeferUsage>, fields: DeferrableFields}> */
    public array $deferred = [];

    /** @param array<int, DeferUsage> $currentOwners The fragments that wait for the fields executed now */
    public function __construct(DeferrableFields $fields, array $currentOwners)
    {
        $this->fields = new DeferrableFields();

        foreach ($fields as $responseName => $fieldNodes) {
            assert($fieldNodes instanceof DeferrableFieldNodes, 'Fields are only added with their `@defer`.');
            $owners = $fieldNodes->owners();

            if (count($owners) === count($currentOwners) && array_diff_key($owners, $currentOwners) === []) {
                $this->fields[$responseName] = $fieldNodes;
                continue;
            }

            $ids = array_keys($owners);
            sort($ids);
            $key = implode(' ', $ids);

            $this->deferred[$key] ??= ['owners' => $owners, 'fields' => new DeferrableFields()];
            $this->deferred[$key]['fields'][$responseName] = $fieldNodes;
        }
    }
}
