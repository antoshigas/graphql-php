<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Error\Error;

/**
 * The data of an execution group, and the deferred work found in it.
 */
class ExecutionGroupResult
{
    /** @var array<mixed>|\stdClass */
    public $data;

    /** @var list<Error> */
    public array $errors;

    public IncrementalWork $work;

    /**
     * @param array<mixed>|\stdClass $data
     * @param list<Error> $errors
     */
    public function __construct($data, array $errors, IncrementalWork $work)
    {
        $this->data = $data;
        $this->errors = $errors;
        $this->work = $work;
    }
}
