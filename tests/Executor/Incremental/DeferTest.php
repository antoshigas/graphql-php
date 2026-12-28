<?php declare(strict_types=1);

namespace GraphQL\Tests\Executor\Incremental;

use GraphQL\Deferred;
use GraphQL\Error\InvariantViolation;
use GraphQL\Error\SyntaxError;
use GraphQL\Error\UserError;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\ExperimentalIncrementalExecutionResults;
use GraphQL\Executor\Incremental\IncrementalExecutor;
use GraphQL\Executor\Promise\Adapter\SyncPromise;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Executor\Promise\Adapter\SyncPromiseQueue;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Schema;
use GraphQL\Utils\BuildSchema;
use PHPUnit\Framework\TestCase;

/**
 * Ported from GraphQL.js, followed by tests that are specific to this implementation.
 *
 * GraphQL.js sends everything that is ready at the same time in one payload, this implementation sends each fragment as soon as it is ready.
 * The ported tests therefore accept an expected payload that arrives in several parts, the order of its entries is still compared.
 *
 * Not ported, because there is neither early execution, nor `AbortSignal`, nor `@stream`:
 * - it('Does execute deferred fragments early when specified')
 * - it('should allow deferred execution when passed abortSignal, if not aborted')
 * - it('cancels pending deferred tasks with async child stream cleanup')
 *
 * Adapted, because a consumer cancels by not iterating the results any further, which rejects no promise:
 * - it('should stop deferred execution when aborted')
 * - it('should stop deferred execution when aborted mid-execution')
 * - it('cancels pending deferred execution groups')
 * - it('should ignore deferred payloads resolved after cancellation')
 * - it('should ignore deferred errors after cancellation')
 *
 * Tests that GraphQL.js runs with and without early execution are only ported without it.
 *
 * @see https://github.com/graphql/graphql-js/blob/v17.1.0/src/execution/incremental/__tests__/defer-test.ts
 */
final class DeferTest extends TestCase
{
    private const HERO = [
        'name' => 'Luke',
        'id' => 1,
        'friends' => [
            ['name' => 'Han', 'id' => 2],
            ['name' => 'Leia', 'id' => 3],
            ['name' => 'C-3PO', 'id' => 4],
        ],
        'nestedObject' => ['name' => 'NestedObject'],
        'anotherNestedObject' => ['name' => 'AnotherNestedObject'],
    ];

    private const SCHEMA = '
        type Query {
          hero: Hero
          a: a
          g: g
        }

        type Hero {
          id: ID
          name: String
          nonNullName: String!
          friends: [Friend]
          nestedObject: NestedObject
          anotherNestedObject: AnotherNestedObject
        }

        type Friend {
          id: ID
          name: String
          nonNullName: String!
        }

        type NestedObject {
          deeperObject: DeeperObject
          name: String
        }

        type AnotherNestedObject {
          deeperObject: DeeperObject
        }

        type DeeperObject {
          foo: String
          bar: String
          baz: String
          bak: String
        }

        type a {
          b: b
          someField: String
          nonNullErrorField: String!
        }

        type b {
          c: c
          e: e
        }

        type c {
          d: String
          nonNullErrorField: String!
        }

        type e {
          f: String
        }

        type g {
          h: String
        }
    ';

    private const CANCELLATION_SCHEMA = '
        type Todo {
          id: ID
          items: [String]
          author: User
        }

        type User {
          id: ID
          name: String
        }

        type Query {
          todo: Todo
          nonNullableTodo: Todo!
          blocker: String
          scalarList: [String]
          slowScalarList: [String]
        }
    ';

    /** @see it('Can defer fragments containing scalar types') */
    public function testCanDeferFragmentsContainingScalarTypes(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'id' => '1',
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'name' => 'Luke',
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Returns label from defer directive') */
    public function testReturnsLabelFromDeferDirective(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer(label: "defer-label")
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'id' => '1',
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['hero'], 'label' => 'defer-label']],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'name' => 'Luke',
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Treats null defer label the same as no label') */
    public function testTreatsNullDeferLabelTheSameAsNoLabel(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer(label: null)
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => ['hero' => ['id' => '1']],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Can disable defer using if argument') */
    public function testCanDisableDeferUsingIfArgument(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer(if: false)
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            'data' => [
                'hero' => [
                    'id' => '1',
                    'name' => 'Luke',
                ],
            ],
        ], $result);
    }

    /** @see it('Does not disable defer with null if argument') */
    public function testDoesNotDisableDeferWithNullIfArgument(): void
    {
        $query = '
      query HeroNameQuery($shouldDefer: Boolean) {
        hero {
          id
          ...NameFragment @defer(if: $shouldDefer)
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => ['hero' => ['id' => '1']],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Does not execute deferred fragments early when not specified') */
    public function testDoesNotExecuteDeferredFragmentsEarlyWhenNotSpecified(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $order = self::callLog();
        $result = $this->complete($query, [
            'hero' => [
                'id' => static function () use ($order): Deferred {
                    return new Deferred(static function () use ($order): int {
                        $order[] = 'slow-id';

                        return self::HERO['id'];
                    });
                },
                'name' => static function () use ($order): string {
                    $order[] = 'fast-name';

                    return self::HERO['name'];
                },
            ] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'id' => '1',
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'name' => 'Luke',
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);

        self::assertSame(['slow-id', 'fast-name'], $order->getArrayCopy());
    }

    /** @see it('Can defer fragments on the top level Query field') */
    public function testCanDeferFragmentsOnTheTopLevelQueryField(): void
    {
        $query = '
      query HeroNameQuery {
        ...QueryFragment @defer(label: "DeferQuery")
      }
      fragment QueryFragment on Query {
        hero {
          id
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [['id' => '0', 'path' => [], 'label' => 'DeferQuery']],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'hero' => [
                                'id' => '1',
                            ],
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Can defer fragments with errors on the top level Query field') */
    public function testCanDeferFragmentsWithErrorsOnTheTopLevelQueryField(): void
    {
        $query = '
      query HeroNameQuery {
        ...QueryFragment @defer(label: "DeferQuery")
      }
      fragment QueryFragment on Query {
        hero {
          name
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'name' => static function (): void {
                    throw new UserError('bad');
                },
            ] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [['id' => '0', 'path' => [], 'label' => 'DeferQuery']],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'hero' => [
                                'name' => null,
                            ],
                        ],
                        'errors' => [
                            [
                                'message' => 'bad',
                                'locations' => [['line' => 7, 'column' => 11]],
                                'path' => ['hero', 'name'],
                            ],
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Can defer a fragment within an already deferred fragment') */
    public function testCanDeferAFragmentWithinAnAlreadyDeferredFragment(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ...TopFragment @defer(label: "DeferTop")
        }
      }
      fragment TopFragment on Hero {
        id
        ...NestedFragment @defer(label: "DeferNested")
      }
      fragment NestedFragment on Hero {
        friends {
          name
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [['id' => '0', 'path' => ['hero'], 'label' => 'DeferTop']],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '1', 'path' => ['hero'], 'label' => 'DeferNested']],
                'incremental' => [
                    [
                        'data' => [
                            'id' => '1',
                        ],
                        'id' => '0',
                    ],
                    [
                        'data' => [
                            'friends' => [['name' => 'Han'], ['name' => 'Leia'], ['name' => 'C-3PO']],
                        ],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Can defer a fragment that is also not deferred, deferred fragment is first') */
    public function testCanDeferAFragmentThatIsAlsoNotDeferredDeferredFragmentIsFirst(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ...TopFragment @defer(label: "DeferTop")
          ...TopFragment
        }
      }
      fragment TopFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            'data' => [
                'hero' => [
                    'name' => 'Luke',
                ],
            ],
        ], $result);
    }

    /** @see it('Can defer a fragment that is also not deferred, non-deferred fragment is first') */
    public function testCanDeferAFragmentThatIsAlsoNotDeferredNonDeferredFragmentIsFirst(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ...TopFragment
          ...TopFragment @defer(label: "DeferTop")
        }
      }
      fragment TopFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            'data' => [
                'hero' => [
                    'name' => 'Luke',
                ],
            ],
        ], $result);
    }

    /** @see it('Can defer same fragment with different labels') */
    public function testCanDeferSameFragmentWithDifferentLabels(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ...TopFragment @defer(label: "DeferTop1")
          ...TopFragment @defer(label: "DeferTop2")
        }
      }
      fragment TopFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => ['hero' => new \stdClass()],
                'pending' => [
                    ['id' => '0', 'path' => ['hero'], 'label' => 'DeferTop1'],
                    ['id' => '1', 'path' => ['hero'], 'label' => 'DeferTop2'],
                ],
                'hasNext' => true,
            ],
            [
                'hasNext' => false,
                'incremental' => [['id' => '0', 'data' => ['name' => 'Luke']]],
                'completed' => [['id' => '0'], ['id' => '1']],
            ],
        ], $result);
    }

    /** @see it('Can defer same fragment with unlabeled sibling defers') */
    public function testCanDeferSameFragmentWithUnlabeledSiblingDefers(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ...TopFragment @defer
          ...TopFragment @defer
        }
      }
      fragment TopFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => ['hero' => new \stdClass()],
                'pending' => [
                    ['id' => '0', 'path' => ['hero']],
                    ['id' => '1', 'path' => ['hero']],
                ],
                'hasNext' => true,
            ],
            [
                'hasNext' => false,
                'incremental' => [['id' => '0', 'data' => ['name' => 'Luke']]],
                'completed' => [['id' => '0'], ['id' => '1']],
            ],
        ], $result);
    }

    /** @see it('Can defer an inline fragment') */
    public function testCanDeferAnInlineFragment(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ... on Hero @defer(label: "InlineDeferred") {
            name
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => ['hero' => ['id' => '1']],
                'pending' => [['id' => '0', 'path' => ['hero'], 'label' => 'InlineDeferred']],
                'hasNext' => true,
            ],
            [
                'incremental' => [['data' => ['name' => 'Luke'], 'id' => '0']],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Does not emit empty defer fragments') */
    public function testDoesNotEmitEmptyDeferFragments(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ... @defer {
            name @skip(if: true)
          }
        }
      }
      fragment TopFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            'data' => [
                'hero' => new \stdClass(),
            ],
        ], $result);
    }

    /** @see it('Emits children of empty defer fragments') */
    public function testEmitsChildrenOfEmptyDeferFragments(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ... @defer {
            ... @defer {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [['data' => ['name' => 'Luke'], 'id' => '0']],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Can separately emit defer fragments with different labels with varying fields') */
    public function testCanSeparatelyEmitDeferFragmentsWithDifferentLabelsWithVaryingFields(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ... @defer(label: "DeferID") {
            id
          }
          ... @defer(label: "DeferName") {
            name
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['hero'], 'label' => 'DeferID'],
                    ['id' => '1', 'path' => ['hero'], 'label' => 'DeferName'],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'id' => '1',
                        ],
                        'id' => '0',
                    ],
                    [
                        'data' => [
                            'name' => 'Luke',
                        ],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Separately emits defer fragments with different labels with varying subfields') */
    public function testSeparatelyEmitsDeferFragmentsWithDifferentLabelsWithVaryingSubfields(): void
    {
        $query = '
      query HeroNameQuery {
        ... @defer(label: "DeferID") {
          hero {
            id
          }
        }
        ... @defer(label: "DeferName") {
          hero {
            name
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [
                    ['id' => '0', 'path' => [], 'label' => 'DeferID'],
                    ['id' => '1', 'path' => [], 'label' => 'DeferName'],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['hero' => new \stdClass()],
                        'id' => '0',
                    ],
                    [
                        'data' => ['id' => '1'],
                        'id' => '0',
                        'subPath' => ['hero'],
                    ],
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '1',
                        'subPath' => ['hero'],
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Separately emits defer fragments with different labels with varying subfields that return promises') */
    public function testSeparatelyEmitsDeferFragmentsWithDifferentLabelsWithVaryingSubfieldsThatReturnPromises(): void
    {
        $query = '
      query HeroNameQuery {
        ... @defer(label: "DeferID") {
          hero {
            id
          }
        }
        ... @defer(label: "DeferName") {
          hero {
            name
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'id' => static fn (): Deferred => new Deferred(static fn (): string => '1'),
                'name' => static fn (): Deferred => new Deferred(static fn (): string => 'Luke'),
            ],
        ]);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [
                    ['id' => '0', 'path' => [], 'label' => 'DeferID'],
                    ['id' => '1', 'path' => [], 'label' => 'DeferName'],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['hero' => new \stdClass()],
                        'id' => '0',
                    ],
                    [
                        'data' => ['id' => '1'],
                        'id' => '0',
                        'subPath' => ['hero'],
                    ],
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '1',
                        'subPath' => ['hero'],
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Separately emits defer fragments with varying subfields of same priorities but different level of defers') */
    public function testSeparatelyEmitsDeferFragmentsWithVaryingSubfieldsOfSamePrioritiesButDifferentLevelOfDefers(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ... @defer(label: "DeferID") {
            id
          }
        }
        ... @defer(label: "DeferName") {
          hero {
            name
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['hero'], 'label' => 'DeferID'],
                    ['id' => '1', 'path' => [], 'label' => 'DeferName'],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'id' => '1',
                        ],
                        'id' => '0',
                    ],
                    [
                        'data' => [
                            'name' => 'Luke',
                        ],
                        'id' => '1',
                        'subPath' => ['hero'],
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Does not skip non-deferred fragments when a fragment is deferred by parent defer') */
    public function testDoesNotSkipNonDeferredFragmentsWhenAFragmentIsDeferredByParentDefer(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          ... @defer(label: "DeferID") {
            ...F
          }
          ...F
        }
      }
      fragment F on Hero {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            'data' => [
                'hero' => ['name' => 'Luke'],
            ],
        ], $result);
    }

    /** @see it('Separately emits nested defer fragments with varying subfields of same priorities but different level of defers') */
    public function testSeparatelyEmitsNestedDeferFragmentsWithVaryingSubfieldsOfSamePrioritiesButDifferentLevelOfDefers(): void
    {
        $query = '
      query HeroNameQuery {
        ... @defer(label: "DeferName") {
          hero {
            name
            ... @defer(label: "DeferID") {
              id
            }
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [['id' => '0', 'path' => [], 'label' => 'DeferName']],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '1', 'path' => ['hero'], 'label' => 'DeferID']],
                'incremental' => [
                    [
                        'data' => [
                            'hero' => [
                                'name' => 'Luke',
                            ],
                        ],
                        'id' => '0',
                    ],
                    [
                        'data' => [
                            'id' => '1',
                        ],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Initiates deferred grouped field sets only if they have been released as pending') */
    public function testInitiatesDeferredGroupedFieldSetsOnlyIfTheyHaveBeenReleasedAsPending(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            ... @defer {
              b {
                c { d }
              }
            }
          }
        }
        ... @defer {
          a {
            someField
            ... @defer {
              b {
                e { f }
              }
            }
          }
        }
      }
    ';

        $slowField = new SyncPromise();
        $calls = self::callLog();
        $payloads = $this->start($query, [
            'a' => [
                'someField' => $slowField,
                'b' => [
                    'c' => static function () use ($calls): array {
                        $calls[] = 'c';

                        return ['d' => 'd'];
                    },
                    'e' => static function () use ($calls): array {
                        $calls[] = 'e';

                        return ['f' => 'f'];
                    },
                ],
            ],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => new \stdClass(),
            'pending' => [
                ['id' => '0', 'path' => []],
                ['id' => '1', 'path' => []],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        self::assertSame([], $calls->getArrayCopy());
        $payloads->assertNext([
            'pending' => [['id' => '2', 'path' => ['a']]],
            'incremental' => [
                [
                    'data' => ['a' => new \stdClass()],
                    'id' => '0',
                ],
                [
                    'data' => ['b' => new \stdClass()],
                    'id' => '2',
                ],
                [
                    'data' => ['c' => ['d' => 'd']],
                    'id' => '2',
                    'subPath' => ['b'],
                ],
            ],
            'completed' => [['id' => '0'], ['id' => '2']],
            'hasNext' => true,
        ]);

        self::assertSame(['c'], $calls->getArrayCopy());
        $slowField->resolve('someField');
        $payloads->assertNext([
            'pending' => [['id' => '3', 'path' => ['a']]],
            'incremental' => [
                [
                    'data' => ['someField' => 'someField'],
                    'id' => '1',
                    'subPath' => ['a'],
                ],
                [
                    'data' => ['e' => ['f' => 'f']],
                    'id' => '3',
                    'subPath' => ['b'],
                ],
            ],
            'completed' => [['id' => '1'], ['id' => '3']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();

        self::assertSame(['c', 'e'], $calls->getArrayCopy());
    }

    /** @see it('Initiates unique deferred grouped field sets after those that are common to sibling defers') */
    public function testInitiatesUniqueDeferredGroupedFieldSetsAfterThoseThatAreCommonToSiblingDefers(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            ... @defer {
              b {
                c { d }
              }
            }
          }
        }
        ... @defer {
          a {
            ... @defer {
              b {
                c { d }
                e { f }
              }
            }
          }
        }
      }
    ';

        $c = new SyncPromise();
        $calls = self::callLog();
        $payloads = $this->start($query, [
            'a' => [
                'b' => [
                    'c' => static function () use ($calls, $c): SyncPromise {
                        $calls[] = 'c';

                        return $c->then(static function () use ($calls): array {
                            $calls[] = 'c resolved';

                            return ['d' => 'd'];
                        });
                    },
                    'e' => static function () use ($calls): array {
                        $calls[] = 'e';

                        return ['f' => 'f'];
                    },
                ],
            ],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => new \stdClass(),
            'pending' => [
                ['id' => '0', 'path' => []],
                ['id' => '1', 'path' => []],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        self::assertSame([], $calls->getArrayCopy());
        $payloads->assertNext([
            'pending' => [
                ['id' => '2', 'path' => ['a']],
                ['id' => '3', 'path' => ['a']],
            ],
            'incremental' => [
                [
                    'data' => ['a' => new \stdClass()],
                    'id' => '0',
                ],
            ],
            'completed' => [['id' => '0'], ['id' => '1']],
            'hasNext' => true,
        ]);

        self::assertSame([], $calls->getArrayCopy());
        $c->resolve(null);
        $payloads->assertNext([
            'incremental' => [
                [
                    'data' => ['b' => ['c' => ['d' => 'd']]],
                    'id' => '2',
                ],
                [
                    'data' => ['e' => ['f' => 'f']],
                    'id' => '3',
                    'subPath' => ['b'],
                ],
            ],
            'completed' => [['id' => '2'], ['id' => '3']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();

        self::assertSame(['c', 'c resolved', 'e'], $calls->getArrayCopy());
    }

    /** @see it('Can deduplicate multiple defers on the same object') */
    public function testCanDeduplicateMultipleDefersOnTheSameObject(): void
    {
        $query = '
      query {
        hero {
          friends {
            ... @defer {
              ...FriendFrag
              ... @defer {
                ...FriendFrag
                ... @defer {
                  ...FriendFrag
                  ... @defer {
                    ...FriendFrag
                  }
                }
              }
            }
          }
        }
      }

      fragment FriendFrag on Friend {
        id
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => ['hero' => ['friends' => [new \stdClass(), new \stdClass(), new \stdClass()]]],
                'pending' => [
                    ['id' => '0', 'path' => ['hero', 'friends', 0]],
                    ['id' => '1', 'path' => ['hero', 'friends', 1]],
                    ['id' => '2', 'path' => ['hero', 'friends', 2]],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    ['data' => ['id' => '2', 'name' => 'Han'], 'id' => '0'],
                    ['data' => ['id' => '3', 'name' => 'Leia'], 'id' => '1'],
                    ['data' => ['id' => '4', 'name' => 'C-3PO'], 'id' => '2'],
                ],
                'completed' => [['id' => '0'], ['id' => '1'], ['id' => '2']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Deduplicates fields present in the initial payload') */
    public function testDeduplicatesFieldsPresentInTheInitialPayload(): void
    {
        $query = '
      query {
        hero {
          nestedObject {
            deeperObject {
              foo
            }
          }
          anotherNestedObject {
            deeperObject {
              foo
            }
          }
          ... @defer {
            nestedObject {
              deeperObject {
                bar
              }
            }
            anotherNestedObject {
              deeperObject {
                foo
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'nestedObject' => ['deeperObject' => ['foo' => 'foo', 'bar' => 'bar']],
                'anotherNestedObject' => ['deeperObject' => ['foo' => 'foo']],
            ],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'nestedObject' => [
                            'deeperObject' => [
                                'foo' => 'foo',
                            ],
                        ],
                        'anotherNestedObject' => [
                            'deeperObject' => [
                                'foo' => 'foo',
                            ],
                        ],
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['bar' => 'bar'],
                        'id' => '0',
                        'subPath' => ['nestedObject', 'deeperObject'],
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Deduplicates fields present in a parent defer payload') */
    public function testDeduplicatesFieldsPresentInAParentDeferPayload(): void
    {
        $query = '
      query {
        hero {
          ... @defer {
            nestedObject {
              deeperObject {
                foo
                ... @defer {
                  foo
                  bar
                }
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nestedObject' => ['deeperObject' => ['foo' => 'foo', 'bar' => 'bar']]],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '1', 'path' => ['hero', 'nestedObject', 'deeperObject']]],
                'incremental' => [
                    [
                        'data' => [
                            'nestedObject' => [
                                'deeperObject' => ['foo' => 'foo'],
                            ],
                        ],
                        'id' => '0',
                    ],
                    [
                        'data' => [
                            'bar' => 'bar',
                        ],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Deduplicates fields with deferred fragments at multiple levels') */
    public function testDeduplicatesFieldsWithDeferredFragmentsAtMultipleLevels(): void
    {
        $query = '
      query {
        hero {
          nestedObject {
            deeperObject {
              foo
            }
          }
          ... @defer {
            nestedObject {
              deeperObject {
                foo
                bar
              }
              ... @defer {
                deeperObject {
                  foo
                  bar
                  baz
                  ... @defer {
                    foo
                    bar
                    baz
                    bak
                  }
                }
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'nestedObject' => [
                    'deeperObject' => ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz', 'bak' => 'bak'],
                ],
            ],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'nestedObject' => [
                            'deeperObject' => [
                                'foo' => 'foo',
                            ],
                        ],
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'pending' => [
                    ['id' => '1', 'path' => ['hero', 'nestedObject']],
                    ['id' => '2', 'path' => ['hero', 'nestedObject', 'deeperObject']],
                ],
                'incremental' => [
                    [
                        'data' => ['bar' => 'bar'],
                        'id' => '0',
                        'subPath' => ['nestedObject', 'deeperObject'],
                    ],
                    [
                        'data' => ['baz' => 'baz'],
                        'id' => '1',
                        'subPath' => ['deeperObject'],
                    ],
                    [
                        'data' => ['bak' => 'bak'],
                        'id' => '2',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1'], ['id' => '2']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Deduplicates multiple fields from deferred fragments from different branches occurring at the same level') */
    public function testDeduplicatesMultipleFieldsFromDeferredFragmentsFromDifferentBranchesOccurringAtTheSameLevel(): void
    {
        $query = '
      query {
        hero {
          nestedObject {
            deeperObject {
              ... @defer {
                foo
              }
            }
          }
          ... @defer {
            nestedObject {
              deeperObject {
                ... @defer {
                  foo
                  bar
                }
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nestedObject' => ['deeperObject' => ['foo' => 'foo', 'bar' => 'bar']]],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'nestedObject' => [
                            'deeperObject' => new \stdClass(),
                        ],
                    ],
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['hero', 'nestedObject', 'deeperObject']],
                    ['id' => '1', 'path' => ['hero', 'nestedObject', 'deeperObject']],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'foo' => 'foo',
                        ],
                        'id' => '0',
                    ],
                    [
                        'data' => [
                            'bar' => 'bar',
                        ],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Deduplicate fields with deferred fragments in different branches at multiple non-overlapping levels') */
    public function testDeduplicateFieldsWithDeferredFragmentsInDifferentBranchesAtMultipleNonOverlappingLevels(): void
    {
        $query = '
      query {
        a {
          b {
            c {
              d
            }
            ... @defer {
              e {
                f
              }
            }
          }
        }
        ... @defer {
          a {
            b {
              e {
                f
              }
            }
          }
          g {
            h
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'b' => [
                    'c' => ['d' => 'd'],
                    'e' => ['f' => 'f'],
                ],
            ],
            'g' => ['h' => 'h'],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => [
                        'b' => [
                            'c' => [
                                'd' => 'd',
                            ],
                        ],
                    ],
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['a', 'b']],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['e' => ['f' => 'f']],
                        'id' => '0',
                    ],
                    [
                        'data' => ['g' => ['h' => 'h']],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Correctly bundles varying subfields into incremental data records unique by defer combination, ignoring fields in a fragment masked by a parent defer') */
    public function testCorrectlyBundlesVaryingSubfieldsIntoIncrementalDataRecordsUniqueByDeferCombinationIgnoringFieldsInAFragmentMaskedByAParentDefer(): void
    {
        $query = '
      query HeroNameQuery {
        ... @defer {
          hero {
            id
          }
        }
        ... @defer {
          hero {
            name
            shouldBeWithNameDespiteAdditionalDefer: name
            ... @defer {
              shouldBeWithNameDespiteAdditionalDefer: name
            }
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [
                    ['id' => '0', 'path' => []],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['hero' => new \stdClass()],
                        'id' => '0',
                    ],
                    [
                        'data' => ['id' => '1'],
                        'id' => '0',
                        'subPath' => ['hero'],
                    ],
                    [
                        'data' => [
                            'name' => 'Luke',
                            'shouldBeWithNameDespiteAdditionalDefer' => 'Luke',
                        ],
                        'id' => '1',
                        'subPath' => ['hero'],
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Nulls cross defer boundaries, null first') */
    public function testNullsCrossDeferBoundariesNullFirst(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            someField
            b {
              c {
                nonNullErrorField
              }
            }
          }
        }
        a {
          ... @defer {
            b {
              c {
                d
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => ['b' => ['c' => ['d' => 'd']], 'someField' => 'someField'],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['a']],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['b' => ['c' => new \stdClass()]],
                        'id' => '0',
                    ],
                    [
                        'data' => ['d' => 'd'],
                        'id' => '0',
                        'subPath' => ['b', 'c'],
                    ],
                ],
                'completed' => [
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 8, 'column' => 17]],
                                'path' => ['a', 'b', 'c', 'nonNullErrorField'],
                            ],
                        ],
                    ],
                    ['id' => '0'],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Nulls cross defer boundaries, value first') */
    public function testNullsCrossDeferBoundariesValueFirst(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            b {
              c {
                d
              }
            }
          }
        }
        a {
          ... @defer {
            someField
            b {
              c {
                nonNullErrorField
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'b' => ['c' => ['d' => 'd'], 'nonNullErrorFIeld' => null],
                'someField' => 'someField',
            ],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['a']],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['b' => ['c' => new \stdClass()]],
                        'id' => '0',
                    ],
                    [
                        'data' => ['d' => 'd'],
                        'id' => '1',
                        'subPath' => ['a', 'b', 'c'],
                    ],
                ],
                'completed' => [
                    ['id' => '1'],
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 17, 'column' => 17]],
                                'path' => ['a', 'b', 'c', 'nonNullErrorField'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Nulls cross defer boundaries, failed fragment with slower shared child execution groups') */
    public function testNullsCrossDeferBoundariesFailedFragmentWithSlowerSharedChildExecutionGroups(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            someField
            nonNullErrorField
            b {
              c {
                d
              }
            }
          }
        }
        a {
          ... @defer {
            someField
            b {
              e {
                f
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'b' => ['c' => ['d' => 'd'], 'e' => ['f' => 'f']],
                'someField' => new Deferred(static fn (): string => 'someField'),
            ],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['a']],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'completed' => [
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "a.nonNullErrorField".',
                                'locations' => [['line' => 6, 'column' => 13]],
                                'path' => ['a', 'nonNullErrorField'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['b' => new \stdClass(), 'someField' => 'someField'],
                        'id' => '0',
                    ],
                    [
                        'data' => ['e' => ['f' => 'f']],
                        'id' => '0',
                        'subPath' => ['b'],
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Announces a nested fragment before completing its shared failure') */
    public function testAnnouncesANestedFragmentBeforeCompletingItsSharedFailure(): void
    {
        $query = '
      {
        hero {
          ... @defer(label: "R") {
            nonNullName
          }
          ... @defer(label: "P") {
            name
            ... @defer(label: "C") {
              nonNullName
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['name' => 'Luke', 'nonNullName' => null],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['hero'], 'label' => 'R'],
                    ['id' => '1', 'path' => ['hero'], 'label' => 'P'],
                ],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '2', 'path' => ['hero'], 'label' => 'C']],
                'incremental' => [
                    [
                        'id' => '1',
                        'data' => ['name' => 'Luke'],
                    ],
                ],
                'completed' => [
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [
                                    ['line' => 5, 'column' => 13],
                                    ['line' => 10, 'column' => 15],
                                ],
                                'path' => ['hero', 'nonNullName'],
                            ],
                        ],
                    ],
                    ['id' => '1'],
                    [
                        'id' => '2',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [
                                    ['line' => 5, 'column' => 13],
                                    ['line' => 10, 'column' => 15],
                                ],
                                'path' => ['hero', 'nonNullName'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Reports one cached shared failure when a nested fragment is announced') */
    public function testReportsOneCachedSharedFailureWhenANestedFragmentIsAnnounced(): void
    {
        $query = '
      {
        hero {
          ... @defer(label: "R1") {
            first: nonNullName
          }
          ... @defer(label: "R2") {
            second: nonNullName
          }
          ... @defer(label: "P") {
            name
            ... @defer(label: "C") {
              first: nonNullName
              second: nonNullName
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['name' => 'Luke', 'nonNullName' => null],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['hero'], 'label' => 'R1'],
                    ['id' => '1', 'path' => ['hero'], 'label' => 'R2'],
                    ['id' => '2', 'path' => ['hero'], 'label' => 'P'],
                ],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '3', 'path' => ['hero'], 'label' => 'C']],
                'incremental' => [
                    [
                        'id' => '2',
                        'data' => ['name' => 'Luke'],
                    ],
                ],
                'completed' => [
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [
                                    ['line' => 5, 'column' => 13],
                                    ['line' => 13, 'column' => 15],
                                ],
                                'path' => ['hero', 'first'],
                            ],
                        ],
                    ],
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [
                                    ['line' => 8, 'column' => 13],
                                    ['line' => 14, 'column' => 15],
                                ],
                                'path' => ['hero', 'second'],
                            ],
                        ],
                    ],
                    ['id' => '2'],
                    [
                        'id' => '3',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [
                                    ['line' => 5, 'column' => 13],
                                    ['line' => 13, 'column' => 15],
                                ],
                                'path' => ['hero', 'first'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Replays cached failures in field order after independent child work succeeds') */
    public function testReplaysCachedFailuresInFieldOrderAfterIndependentChildWorkSucceeds(): void
    {
        $query = '
      {
        hero {
          ... @defer(label: "P") {
            name
            ... @defer(label: "C") {
              id
              first: nonNullName
              second: nonNullName
            }
          }
          ... @defer(label: "R1") {
            first: nonNullName
          }
          ... @defer(label: "R2") {
            second: nonNullName
          }
        }
      }
    ';

        $first = new SyncPromise();
        $name = new SyncPromise();
        $idCalls = self::callLog();
        $nonNullNameCalls = self::callLog();
        $payloads = $this->start($query, [
            'hero' => [
                'id' => static function () use ($idCalls): int {
                    $idCalls[] = 'id';

                    return 1;
                },
                'name' => $name,
                'nonNullName' => static function ($hero, array $args, $context, ResolveInfo $info) use ($nonNullNameCalls, $first): ?SyncPromise {
                    $nonNullNameCalls[] = 'nonNullName';

                    return end($info->path) === 'first' ? $first : null;
                },
            ],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => ['hero' => new \stdClass()],
            'pending' => [
                ['id' => '0', 'path' => ['hero'], 'label' => 'P'],
                ['id' => '1', 'path' => ['hero'], 'label' => 'R1'],
                ['id' => '2', 'path' => ['hero'], 'label' => 'R2'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '2',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                            'locations' => [
                                ['line' => 9, 'column' => 15],
                                ['line' => 16, 'column' => 13],
                            ],
                            'path' => ['hero', 'second'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        $first->resolve(null);
        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '1',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                            'locations' => [
                                ['line' => 8, 'column' => 15],
                                ['line' => 13, 'column' => 13],
                            ],
                            'path' => ['hero', 'first'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        $name->resolve('Luke');
        $payloads->assertNext([
            'pending' => [['id' => '3', 'path' => ['hero'], 'label' => 'C']],
            'incremental' => [['id' => '0', 'data' => ['name' => 'Luke']]],
            'completed' => [
                ['id' => '0'],
                [
                    'id' => '3',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                            'locations' => [
                                ['line' => 8, 'column' => 15],
                                ['line' => 13, 'column' => 13],
                            ],
                            'path' => ['hero', 'first'],
                        ],
                    ],
                ],
            ],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();

        self::assertCount(1, $idCalls);
        self::assertCount(2, $nonNullNameCalls);
    }

    /** @see it('Discards deferred descendants discovered after their parent fails while retaining a live owner') */
    public function testDiscardsDeferredDescendantsDiscoveredAfterTheirParentFailsWhileRetainingALiveOwner(): void
    {
        $schema = BuildSchema::build('
      type Query {
        bad: String!
        parent: String
        user: User
      }
      type User {
        bad: String!
      }
    ');

        $query = '
      {
        ... @defer(label: "P") {
          bad
          user {
            ... @defer(label: "Empty") {
              ... @defer(label: "Discarded") {
                x: bad
              }
            }
          }
        }
        ... @defer(label: "Q") {
          parent
          user {
            ... @defer(label: "D") {
              x: bad
            }
          }
        }
        ... @defer(label: "R") {
          user {
            x: bad
          }
        }
      }
    ';

        $user = new SyncPromise();
        $parent = new SyncPromise();
        $payloads = $this->start(
            $query,
            ['bad' => null, 'parent' => $parent, 'user' => $user],
            $schema
        );

        IncrementalResponse::assertSamePayload([
            'data' => new \stdClass(),
            'pending' => [
                ['id' => '0', 'path' => [], 'label' => 'P'],
                ['id' => '1', 'path' => [], 'label' => 'Q'],
                ['id' => '2', 'path' => [], 'label' => 'R'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '0',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Query.bad".',
                            'locations' => [['line' => 4, 'column' => 11]],
                            'path' => ['bad'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        $user->resolve(['bad' => null]);
        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '2',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "User.bad".',
                            'locations' => [
                                ['line' => 8, 'column' => 17],
                                ['line' => 17, 'column' => 15],
                                ['line' => 23, 'column' => 13],
                            ],
                            'path' => ['user', 'x'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        $parent->resolve('parent');
        $payloads->assertNext([
            'pending' => [['id' => '3', 'path' => ['user'], 'label' => 'D']],
            'incremental' => [
                ['id' => '1', 'data' => ['user' => new \stdClass()]],
                ['id' => '1', 'data' => ['parent' => 'parent']],
            ],
            'completed' => [
                ['id' => '1'],
                [
                    'id' => '3',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "User.bad".',
                            'locations' => [
                                ['line' => 8, 'column' => 17],
                                ['line' => 17, 'column' => 15],
                                ['line' => 23, 'column' => 13],
                            ],
                            'path' => ['user', 'x'],
                        ],
                    ],
                ],
            ],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();
    }

    /**
     * @see it('Ignores late shared outcomes after a fragment and its descendants fail (rejectLate: ${rejectLate})')
     *
     * @dataProvider provideRejectLate
     */
    public function testIgnoresLateSharedOutcomesAfterAFragmentAndItsDescendantsFail(bool $rejectLate): void
    {
        $schema = BuildSchema::build('
        type Query {
          bad: String!
          parent: String
          keep: String
          value: String
          lateBad: String!
        }
      ');

        $query = '
        {
          ... @defer(label: "R") {
            bad
            root: value
            descendant: value
            lateBad
          }
          ... @defer(label: "P") {
            parent
            ... @defer(label: "C") {
              bad
              ... @defer(label: "D") {
                descendant: value
                lateBad
              }
            }
          }
          ... @defer(label: "K") {
            keep
          }
        }
      ';

        $parent = new SyncPromise();
        $keep = new SyncPromise();
        $value = new SyncPromise();
        $late = new SyncPromise();
        $valueCalls = self::callLog();
        $payloads = $this->start(
            $query,
            [
                'bad' => null,
                'parent' => $parent,
                'keep' => $keep,
                'value' => static function ($root, array $args, $context, ResolveInfo $info) use ($valueCalls, $value): SyncPromise {
                    $valueCalls[] = $info->fieldNodes[0]->alias->value ?? $info->fieldName;

                    return $value;
                },
                'lateBad' => $late,
            ],
            $schema
        );

        IncrementalResponse::assertSamePayload([
            'data' => new \stdClass(),
            'pending' => [
                ['id' => '0', 'path' => [], 'label' => 'R'],
                ['id' => '1', 'path' => [], 'label' => 'P'],
                ['id' => '2', 'path' => [], 'label' => 'K'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '0',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Query.bad".',
                            'locations' => [
                                ['line' => 4, 'column' => 13],
                                ['line' => 12, 'column' => 15],
                            ],
                            'path' => ['bad'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        $parent->resolve('parent');
        $payloads->assertNext([
            'pending' => [['id' => '3', 'path' => [], 'label' => 'C']],
            'incremental' => [['id' => '1', 'data' => ['parent' => 'parent']]],
            'completed' => [
                ['id' => '1'],
                [
                    'id' => '3',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Query.bad".',
                            'locations' => [
                                ['line' => 4, 'column' => 13],
                                ['line' => 12, 'column' => 15],
                            ],
                            'path' => ['bad'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        // Keep K pending while work owned by the failed fragments settles.
        $value->resolve('late');
        if ($rejectLate) {
            $late->reject(new \Exception('late failure'));
        } else {
            $late->resolve('late');
        }

        SyncPromiseQueue::run();
        $keep->resolve('kept');
        $payloads->assertNext([
            'incremental' => [['id' => '2', 'data' => ['keep' => 'kept']]],
            'completed' => [['id' => '2']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();

        // GraphQL.js also calls the resolver of `root`, which only the failed fragment R needs
        self::assertSame(['descendant'], $valueCalls->getArrayCopy());
    }

    /** @see it('Delivers a buffered shared value after its other fragment fails (enableEarlyExecution: ${enableEarlyExecution})') */
    public function testDeliversABufferedSharedValueAfterItsOtherFragmentFails(): void
    {
        $query = '
        {
          hero {
            ... @defer(label: "R") {
              nonNullName
              id
            }
            ... @defer(label: "P") {
              name
              ... @defer(label: "C") {
                id
              }
            }
          }
        }
      ';

        $name = new SyncPromise();
        $payloads = $this->start($query, [
            'hero' => ['id' => 1, 'name' => $name, 'nonNullName' => null],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => [
                'hero' => new \stdClass(),
            ],
            'pending' => [
                ['id' => '0', 'path' => ['hero'], 'label' => 'R'],
                ['id' => '1', 'path' => ['hero'], 'label' => 'P'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '0',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                            'locations' => [['line' => 5, 'column' => 15]],
                            'path' => ['hero', 'nonNullName'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        // The failure of the other fragment does not affect C, which waits for the name of P
        $name->resolve('Luke');
        $payloads->assertNext([
            'pending' => [['id' => '2', 'path' => ['hero'], 'label' => 'C']],
            'incremental' => [
                [
                    'id' => '1',
                    'data' => ['name' => 'Luke'],
                ],
                [
                    'id' => '2',
                    'data' => ['id' => '1'],
                ],
            ],
            'completed' => [['id' => '1'], ['id' => '2']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();
    }

    /** @see it('Delivers a shared value before another fragment finishes its separate field') */
    public function testDeliversASharedValueBeforeAnotherFragmentFinishesItsSeparateField(): void
    {
        $query = '
      {
        hero {
          ... @defer(label: "R") {
            nonNullName
            id
          }
          ... @defer(label: "P") {
            name
            ... @defer(label: "C") {
              id
            }
          }
        }
      }
    ';

        $name = new SyncPromise();
        $nonNullName = new SyncPromise();
        $payloads = $this->start($query, [
            'hero' => ['id' => 1, 'name' => $name, 'nonNullName' => $nonNullName],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => ['hero' => new \stdClass()],
            'pending' => [
                ['id' => '0', 'path' => ['hero'], 'label' => 'R'],
                ['id' => '1', 'path' => ['hero'], 'label' => 'P'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $name->resolve('Luke');
        $payloads->assertNext([
            'pending' => [['id' => '2', 'path' => ['hero'], 'label' => 'C']],
            'incremental' => [
                ['id' => '1', 'data' => ['name' => 'Luke']],
                ['id' => '2', 'data' => ['id' => '1']],
            ],
            'completed' => [['id' => '1'], ['id' => '2']],
            'hasNext' => true,
        ]);

        $nonNullName->resolve('Luke');
        $payloads->assertNext([
            'incremental' => [['id' => '0', 'data' => ['nonNullName' => 'Luke']]],
            'completed' => [['id' => '0']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();
    }

    /** @see it('Delivers shared child data when the second parent finishes before the first child') */
    public function testDeliversSharedChildDataWhenTheSecondParentFinishesBeforeTheFirstChild(): void
    {
        $query = '
      {
        hero {
          ... @defer(label: "P1") {
            name
            ... @defer(label: "C1") {
              id
              friends { name }
            }
          }
          ... @defer(label: "P2") {
            nonNullName
            ... @defer(label: "C2") {
              id
            }
          }
        }
      }
    ';

        $nonNullName = new SyncPromise();
        $friends = new SyncPromise();
        $payloads = $this->start($query, [
            'hero' => [
                'id' => 1,
                'name' => 'Luke',
                'nonNullName' => $nonNullName,
                'friends' => $friends,
            ],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => ['hero' => new \stdClass()],
            'pending' => [
                ['id' => '0', 'path' => ['hero'], 'label' => 'P1'],
                ['id' => '1', 'path' => ['hero'], 'label' => 'P2'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'pending' => [['id' => '2', 'path' => ['hero'], 'label' => 'C1']],
            'incremental' => [['id' => '0', 'data' => ['name' => 'Luke']]],
            'completed' => [['id' => '0']],
            'hasNext' => true,
        ]);

        $nonNullName->resolve('Luke');
        $payloads->assertNext([
            'pending' => [['id' => '3', 'path' => ['hero'], 'label' => 'C2']],
            'incremental' => [
                ['id' => '1', 'data' => ['nonNullName' => 'Luke']],
                ['id' => '3', 'data' => ['id' => '1']],
            ],
            'completed' => [['id' => '1'], ['id' => '3']],
            'hasNext' => true,
        ]);

        $friends->resolve(self::HERO['friends']);
        $payloads->assertNext([
            'incremental' => [
                [
                    'id' => '2',
                    'data' => [
                        'friends' => [['name' => 'Han'], ['name' => 'Leia'], ['name' => 'C-3PO']],
                    ],
                ],
            ],
            'completed' => [['id' => '2']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();
    }

    /** @see it('Finishes a later shared owner without repeating data delivered after another owner failed') */
    public function testFinishesALaterSharedOwnerWithoutRepeatingDataDeliveredAfterAnotherOwnerFailed(): void
    {
        $query = '
      {
        hero {
          ... @defer(label: "R") {
            nonNullName
            id
          }
          ... @defer(label: "P1") {
            name
            ... @defer(label: "C1") {
              id
            }
          }
          ... @defer(label: "P2") {
            nestedObject { name }
            ... @defer(label: "C2") {
              id
              friends { name }
            }
          }
        }
      }
    ';

        $name = new SyncPromise();
        $nestedObject = new SyncPromise();
        $idCalls = self::callLog();
        $payloads = $this->start($query, [
            'hero' => [
                'id' => static function () use ($idCalls): int {
                    $idCalls[] = 'id';

                    return 1;
                },
                'name' => $name,
                'nonNullName' => null,
                'nestedObject' => $nestedObject,
                'friends' => self::HERO['friends'],
            ],
        ]);

        IncrementalResponse::assertSamePayload([
            'data' => ['hero' => new \stdClass()],
            'pending' => [
                ['id' => '0', 'path' => ['hero'], 'label' => 'R'],
                ['id' => '1', 'path' => ['hero'], 'label' => 'P1'],
                ['id' => '2', 'path' => ['hero'], 'label' => 'P2'],
            ],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'completed' => [
                [
                    'id' => '0',
                    'errors' => [
                        [
                            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                            'locations' => [['line' => 5, 'column' => 13]],
                            'path' => ['hero', 'nonNullName'],
                        ],
                    ],
                ],
            ],
            'hasNext' => true,
        ]);

        $name->resolve('Luke');
        $payloads->assertNext([
            'pending' => [['id' => '3', 'path' => ['hero'], 'label' => 'C1']],
            'incremental' => [
                ['id' => '1', 'data' => ['name' => 'Luke']],
                ['id' => '3', 'data' => ['id' => '1']],
            ],
            'completed' => [['id' => '1'], ['id' => '3']],
            'hasNext' => true,
        ]);

        $nestedObject->resolve(['name' => 'parent']);
        $payloads->assertNext([
            'pending' => [['id' => '4', 'path' => ['hero'], 'label' => 'C2']],
            'incremental' => [
                ['id' => '2', 'data' => ['nestedObject' => ['name' => 'parent']]],
                [
                    'id' => '4',
                    'data' => [
                        'friends' => [['name' => 'Han'], ['name' => 'Leia'], ['name' => 'C-3PO']],
                    ],
                ],
            ],
            'completed' => [['id' => '2'], ['id' => '4']],
            'hasNext' => false,
        ]);

        $payloads->assertFinished();

        self::assertCount(1, $idCalls);
    }

    /** @see it('Handles cancelling child deferred fragments if parent fragment fails') */
    public function testHandlesCancellingChildDeferredFragmentsIfParentFragmentFails(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            someField
            b {
              c {
                nonNullErrorField
              }
            }
          }
          ... @defer {
            a {
              someField
            }
          }
        }
        a {
          ... @defer {
            b {
              c {
                d
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => ['b' => ['c' => ['d' => 'd']], 'someField' => 'someField'],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['a']],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['b' => ['c' => new \stdClass()]],
                        'id' => '0',
                    ],
                    [
                        'data' => ['d' => 'd'],
                        'id' => '0',
                        'subPath' => ['b', 'c'],
                    ],
                ],
                'completed' => [
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 8, 'column' => 17]],
                                'path' => ['a', 'b', 'c', 'nonNullErrorField'],
                            ],
                        ],
                    ],
                    ['id' => '0'],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Handles multiple erroring deferred grouped field sets') */
    public function testHandlesMultipleErroringDeferredGroupedFieldSets(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            b {
              c {
                someError: nonNullErrorField
              }
            }
          }
        }
        ... @defer {
          a {
            b {
              c {
                anotherError: nonNullErrorField
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'b' => ['c' => ['nonNullErrorField' => null]],
            ],
        ]);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [
                    ['id' => '0', 'path' => []],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'completed' => [
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 7, 'column' => 17]],
                                'path' => ['a', 'b', 'c', 'someError'],
                            ],
                        ],
                    ],
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 16, 'column' => 17]],
                                'path' => ['a', 'b', 'c', 'anotherError'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Handles multiple erroring deferred grouped field sets for the same fragment') */
    public function testHandlesMultipleErroringDeferredGroupedFieldSetsForTheSameFragment(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            b {
              someC: c {
                d: d
              }
              anotherC: c {
                d: d
              }
            }
          }
        }
        ... @defer {
          a {
            b {
              someC: c {
                someError: nonNullErrorField
              }
              anotherC: c {
                anotherError: nonNullErrorField
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'b' => ['c' => ['d' => 'd', 'nonNullErrorField' => null]],
            ],
        ]);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [
                    ['id' => '0', 'path' => []],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['a' => ['b' => ['someC' => new \stdClass(), 'anotherC' => new \stdClass()]]],
                        'id' => '0',
                    ],
                    [
                        'data' => ['d' => 'd'],
                        'id' => '0',
                        'subPath' => ['a', 'b', 'someC'],
                    ],
                    [
                        'data' => ['d' => 'd'],
                        'id' => '0',
                        'subPath' => ['a', 'b', 'anotherC'],
                    ],
                ],
                'completed' => [
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 19, 'column' => 17]],
                                'path' => ['a', 'b', 'someC', 'someError'],
                            ],
                        ],
                    ],
                    ['id' => '0'],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('filters a payload with a null that cannot be merged') */
    public function testFiltersAPayloadWithANullThatCannotBeMerged(): void
    {
        $query = '
      query {
        ... @defer {
          a {
            someField
            b {
              c {
                nonNullErrorField
              }
            }
          }
        }
        a {
          ... @defer {
            b {
              c {
                d
              }
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'b' => [
                    'c' => [
                        'd' => 'd',
                        'nonNullErrorField' => static fn (): Deferred => new Deferred(static fn () => null),
                    ],
                ],
                'someField' => 'someField',
            ],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => new \stdClass(),
                ],
                'pending' => [
                    ['id' => '0', 'path' => ['a']],
                    ['id' => '1', 'path' => []],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['b' => ['c' => new \stdClass()]],
                        'id' => '0',
                    ],
                    [
                        'data' => ['d' => 'd'],
                        'id' => '0',
                        'subPath' => ['b', 'c'],
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => true,
            ],
            [
                'completed' => [
                    [
                        'id' => '1',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "c.nonNullErrorField".',
                                'locations' => [['line' => 8, 'column' => 17]],
                                'path' => ['a', 'b', 'c', 'nonNullErrorField'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Cancels deferred fields when initial result exhibits null bubbling cancelling the defer') */
    public function testCancelsDeferredFieldsWhenInitialResultExhibitsNullBubblingCancellingTheDefer(): void
    {
        $query = '
      query {
        hero {
          nonNullName
          ... @defer {
            name
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => static fn () => null] + self::HERO,
        ]);

        self::assertResponse([
            'data' => [
                'hero' => null,
            ],
            'errors' => [
                [
                    'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                    'locations' => [['line' => 4, 'column' => 11]],
                    'path' => ['hero', 'nonNullName'],
                ],
            ],
        ], $result);
    }

    /** @see it('Cancels deferred fields when initial result exhibits null bubbling cancelling new fields') */
    public function testCancelsDeferredFieldsWhenInitialResultExhibitsNullBubblingCancellingNewFields(): void
    {
        $query = '
      query {
        hero {
          nonNullName
        }
        ... @defer {
          hero {
            name
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => static fn () => null] + self::HERO,
        ]);

        self::assertResponse([
            'data' => [
                'hero' => null,
            ],
            'errors' => [
                [
                    'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                    'locations' => [['line' => 4, 'column' => 11]],
                    'path' => ['hero', 'nonNullName'],
                ],
            ],
        ], $result);
    }

    /** @see it('Keeps deferred work outside nulled error paths') */
    public function testKeepsDeferredWorkOutsideNulledErrorPaths(): void
    {
        $query = '
      query {
        a {
          ... @defer {
            someField
          }
          nonNullErrorField
        }
        g {
          ... @defer {
            h
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'a' => [
                'someField' => 'someField',
                'nonNullErrorField' => null,
            ],
            'g' => [
                'h' => 'value',
            ],
        ]);

        self::assertResponse([
            [
                'data' => [
                    'a' => null,
                    'g' => new \stdClass(),
                ],
                'errors' => [
                    [
                        'message' => 'Cannot return null for non-nullable field "a.nonNullErrorField".',
                        'locations' => [['line' => 7, 'column' => 11]],
                        'path' => ['a', 'nonNullErrorField'],
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['g']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'h' => 'value',
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Stops late initial-path completion before publishing a deferred response') */
    public function testStopsLateInitialPathCompletionBeforePublishingADeferredResponse(): void
    {
        $schema = BuildSchema::build('
      schema {
        query: LateInitialQuery
      }

      type LateInitialQuery {
        parent: LateInitialParent
        g: LateInitialG
      }

      type LateInitialParent {
        boom: String!
        side: LateInitialSide
      }

      type LateInitialSide {
        value: String
      }

      type LateInitialG {
        h: String
      }
    ');

        $query = '
      query {
        parent {
          boom
          side {
            value
          }
        }
        g {
          ... @defer {
            h
          }
        }
      }
    ';

        $boom = new SyncPromise();
        $side = new SyncPromise();
        $promise = $this->execute(
            $query,
            [
                'parent' => [
                    'boom' => static fn (): SyncPromise => $boom,
                    'side' => static fn (): SyncPromise => $side,
                ],
                'g' => ['h' => 'value'],
            ],
            $schema
        );

        $boom->reject(new UserError('boom'));
        $payloads = self::incrementalResponse($promise);

        IncrementalResponse::assertSamePayload([
            'data' => [
                'parent' => null,
                'g' => new \stdClass(),
            ],
            'errors' => [
                [
                    'message' => 'boom',
                    'locations' => [['line' => 4, 'column' => 11]],
                    'path' => ['parent', 'boom'],
                ],
            ],
            'pending' => [['id' => '0', 'path' => ['g']]],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'incremental' => [
                [
                    'data' => [
                        'h' => 'value',
                    ],
                    'id' => '0',
                ],
            ],
            'completed' => [['id' => '0']],
            'hasNext' => false,
        ]);

        $lateValueCalls = self::callLog();
        $side->resolve([
            'value' => static function () use ($lateValueCalls): string {
                $lateValueCalls[] = 'value';

                return 'late value';
            },
        ]);
        SyncPromiseQueue::run();
        self::assertCount(0, $lateValueCalls);

        $payloads->assertFinished();
        self::assertCount(0, $lateValueCalls);
    }

    /** @see it('Cancels deferred fields when deferred result exhibits null bubbling') */
    public function testCancelsDeferredFieldsWhenDeferredResultExhibitsNullBubbling(): void
    {
        $query = '
      query {
        ... @defer {
          hero {
            nonNullName
            name
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => static fn () => null] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => new \stdClass(),
                'pending' => [['id' => '0', 'path' => []]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => [
                            'hero' => null,
                        ],
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [['line' => 5, 'column' => 13]],
                                'path' => ['hero', 'nonNullName'],
                            ],
                        ],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Stops late deferred payload completion after deferred null bubbling') */
    public function testStopsLateDeferredPayloadCompletionAfterDeferredNullBubbling(): void
    {
        $schema = BuildSchema::build('
      schema {
        query: LateDeferredQuery
      }

      type LateDeferredQuery {
        parent: LateDeferredParent
      }

      type LateDeferredParent {
        side: LateDeferredSide
        boom: String!
      }

      type LateDeferredSide {
        value: String
      }
    ');

        $query = '
      query {
        ... @defer {
          parent {
            side {
              value
            }
            boom
          }
        }
      }
    ';

        $boom = new SyncPromise();
        $side = new SyncPromise();
        $promise = $this->execute(
            $query,
            [
                'parent' => [
                    'side' => static fn (): SyncPromise => $side,
                    'boom' => static fn (): SyncPromise => $boom,
                ],
            ],
            $schema
        );

        $boom->reject(new UserError('boom'));
        $payloads = self::incrementalResponse($promise);

        IncrementalResponse::assertSamePayload([
            'data' => new \stdClass(),
            'pending' => [['id' => '0', 'path' => []]],
            'hasNext' => true,
        ], $payloads->initialResult);

        $payloads->assertNext([
            'incremental' => [
                [
                    'data' => [
                        'parent' => null,
                    ],
                    'errors' => [
                        [
                            'message' => 'boom',
                            'locations' => [['line' => 8, 'column' => 13]],
                            'path' => ['parent', 'boom'],
                        ],
                    ],
                    'id' => '0',
                ],
            ],
            'completed' => [['id' => '0']],
            'hasNext' => false,
        ]);

        $lateValueCalls = self::callLog();
        $side->resolve([
            'value' => static function () use ($lateValueCalls): string {
                $lateValueCalls[] = 'value';

                return 'late value';
            },
        ]);
        SyncPromiseQueue::run();
        self::assertCount(0, $lateValueCalls);

        $payloads->assertFinished();
        self::assertCount(0, $lateValueCalls);
    }

    /** @see it('Deduplicates list fields') */
    public function testDeduplicatesListFields(): void
    {
        $query = '
      query {
        hero {
          friends {
            name
          }
          ... @defer {
            friends {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            'data' => [
                'hero' => [
                    'friends' => [['name' => 'Han'], ['name' => 'Leia'], ['name' => 'C-3PO']],
                ],
            ],
        ], $result);
    }

    /** @see it('Deduplicates async iterable list fields') */
    public function testDeduplicatesAsyncIterableListFields(): void
    {
        $query = '
      query {
        hero {
          friends {
            name
          }
          ... @defer {
            friends {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'friends' => static function (): \Generator {
                    yield new Deferred(static fn (): array => self::HERO['friends'][0]);
                },
            ] + self::HERO,
        ]);

        self::assertResponse([
            'data' => ['hero' => ['friends' => [['name' => 'Han']]]],
        ], $result);
    }

    /** @see it('Deduplicates empty async iterable list fields') */
    public function testDeduplicatesEmptyAsyncIterableListFields(): void
    {
        $query = '
      query {
        hero {
          friends {
            name
          }
          ... @defer {
            friends {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['friends' => static fn (): \Generator => yield from []] + self::HERO,
        ]);

        self::assertResponse([
            'data' => ['hero' => ['friends' => []]],
        ], $result);
    }

    /** @see it('Does not deduplicate list fields with non-overlapping fields') */
    public function testDoesNotDeduplicateListFieldsWithNonOverlappingFields(): void
    {
        $query = '
      query {
        hero {
          friends {
            name
          }
          ... @defer {
            friends {
              id
            }
          }
        }
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => [
                        'friends' => [['name' => 'Han'], ['name' => 'Leia'], ['name' => 'C-3PO']],
                    ],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['id' => '2'],
                        'id' => '0',
                        'subPath' => ['friends', 0],
                    ],
                    [
                        'data' => ['id' => '3'],
                        'id' => '0',
                        'subPath' => ['friends', 1],
                    ],
                    [
                        'data' => ['id' => '4'],
                        'id' => '0',
                        'subPath' => ['friends', 2],
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Deduplicates list fields that return empty lists') */
    public function testDeduplicatesListFieldsThatReturnEmptyLists(): void
    {
        $query = '
      query {
        hero {
          friends {
            name
          }
          ... @defer {
            friends {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['friends' => static fn (): array => []] + self::HERO,
        ]);

        self::assertResponse([
            'data' => ['hero' => ['friends' => []]],
        ], $result);
    }

    /** @see it('Deduplicates null object fields') */
    public function testDeduplicatesNullObjectFields(): void
    {
        $query = '
      query {
        hero {
          nestedObject {
            name
          }
          ... @defer {
            nestedObject {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nestedObject' => static fn () => null] + self::HERO,
        ]);

        self::assertResponse([
            'data' => ['hero' => ['nestedObject' => null]],
        ], $result);
    }

    /** @see it('Deduplicates promise object fields') */
    public function testDeduplicatesPromiseObjectFields(): void
    {
        $query = '
      query {
        hero {
          nestedObject {
            name
          }
          ... @defer {
            nestedObject {
              name
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'nestedObject' => static fn (): Deferred => new Deferred(static fn (): array => ['name' => 'foo']),
            ],
        ]);

        self::assertResponse([
            'data' => ['hero' => ['nestedObject' => ['name' => 'foo']]],
        ], $result);
    }

    /** @see it('Handles errors thrown in deferred fragments') */
    public function testHandlesErrorsThrownInDeferredFragments(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        name
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'name' => static function (): void {
                    throw new UserError('bad');
                },
            ] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => ['hero' => ['id' => '1']],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['name' => null],
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'bad',
                                'locations' => [['line' => 9, 'column' => 9]],
                                'path' => ['hero', 'name'],
                            ],
                        ],
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Handles non-nullable errors thrown in deferred fragments') */
    public function testHandlesNonNullableErrorsThrownInDeferredFragments(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        nonNullName
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => static fn () => null] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => ['hero' => ['id' => '1']],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'completed' => [
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [['line' => 9, 'column' => 9]],
                                'path' => ['hero', 'nonNullName'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Handles non-nullable errors thrown outside deferred fragments') */
    public function testHandlesNonNullableErrorsThrownOutsideDeferredFragments(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          nonNullName
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        id
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => static fn () => null] + self::HERO,
        ]);

        self::assertResponse([
            'errors' => [
                [
                    'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                    'locations' => [
                        [
                            'line' => 4,
                            'column' => 11,
                        ],
                    ],
                    'path' => ['hero', 'nonNullName'],
                ],
            ],
            'data' => [
                'hero' => null,
            ],
        ], $result);
    }

    /** @see it('Handles async non-nullable errors thrown in deferred fragments') */
    public function testHandlesAsyncNonNullableErrorsThrownInDeferredFragments(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        nonNullName
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'nonNullName' => static fn (): Deferred => new Deferred(static fn () => null),
            ] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => ['hero' => ['id' => '1']],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'completed' => [
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [['line' => 9, 'column' => 9]],
                                'path' => ['hero', 'nonNullName'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Returns payloads in correct order') */
    public function testReturnsPayloadsInCorrectOrder(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        name
        friends {
          ...NestedFragment @defer
        }
      }
      fragment NestedFragment on Friend {
        name
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'name' => static fn (): Deferred => new Deferred(static fn (): string => 'slow'),
            ] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => [
                    'hero' => ['id' => '1'],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'pending' => [
                    ['id' => '1', 'path' => ['hero', 'friends', 0]],
                    ['id' => '2', 'path' => ['hero', 'friends', 1]],
                    ['id' => '3', 'path' => ['hero', 'friends', 2]],
                ],
                'incremental' => [
                    [
                        'data' => ['name' => 'slow', 'friends' => [new \stdClass(), new \stdClass(), new \stdClass()]],
                        'id' => '0',
                    ],
                    ['data' => ['name' => 'Han'], 'id' => '1'],
                    ['data' => ['name' => 'Leia'], 'id' => '2'],
                    ['data' => ['name' => 'C-3PO'], 'id' => '3'],
                ],
                'completed' => [['id' => '0'], ['id' => '1'], ['id' => '2'], ['id' => '3']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Returns payloads from synchronous data in correct order') */
    public function testReturnsPayloadsFromSynchronousDataInCorrectOrder(): void
    {
        $query = '
      query HeroNameQuery {
        hero {
          id
          ...NameFragment @defer
        }
      }
      fragment NameFragment on Hero {
        name
        friends {
          ...NestedFragment @defer
        }
      }
      fragment NestedFragment on Friend {
        name
      }
    ';

        $result = $this->complete($query);

        self::assertResponse([
            [
                'data' => [
                    'hero' => ['id' => '1'],
                ],
                'pending' => [['id' => '0', 'path' => ['hero']]],
                'hasNext' => true,
            ],
            [
                'pending' => [
                    ['id' => '1', 'path' => ['hero', 'friends', 0]],
                    ['id' => '2', 'path' => ['hero', 'friends', 1]],
                    ['id' => '3', 'path' => ['hero', 'friends', 2]],
                ],
                'incremental' => [
                    [
                        'data' => [
                            'name' => 'Luke',
                            'friends' => [new \stdClass(), new \stdClass(), new \stdClass()],
                        ],
                        'id' => '0',
                    ],
                    ['data' => ['name' => 'Han'], 'id' => '1'],
                    ['data' => ['name' => 'Leia'], 'id' => '2'],
                    ['data' => ['name' => 'C-3PO'], 'id' => '3'],
                ],
                'completed' => [['id' => '0'], ['id' => '1'], ['id' => '2'], ['id' => '3']],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** @see it('Filters deferred payloads when a list item returned by an async iterable is nulled') */
    public function testFiltersDeferredPayloadsWhenAListItemReturnedByAnAsyncIterableIsNulled(): void
    {
        $query = '
      query {
        hero {
          friends {
            nonNullName
            ...NameFragment @defer
          }
        }
      }
      fragment NameFragment on Friend {
        name
      }
    ';

        $result = $this->complete($query, [
            'hero' => [
                'friends' => static function (): \Generator {
                    yield new Deferred(static fn (): array => [
                        'nonNullName' => static fn (): Deferred => new Deferred(static fn () => null),
                    ] + self::HERO['friends'][0]);
                },
            ] + self::HERO,
        ]);

        self::assertResponse([
            'data' => [
                'hero' => [
                    'friends' => [null],
                ],
            ],
            'errors' => [
                [
                    'message' => 'Cannot return null for non-nullable field "Friend.nonNullName".',
                    'locations' => [['line' => 5, 'column' => 13]],
                    'path' => ['hero', 'friends', 0, 'nonNullName'],
                ],
            ],
        ], $result);
    }

    /** Verified against GraphQL.js, which has no such test. */
    public function testCompletesAFragmentWhoseFieldIsSharedWithAFailedFragment(): void
    {
        $query = '
      query {
        hero {
          ... @defer {
            name
            nonNullName
          }
          ... @defer {
            name
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => null] + self::HERO,
        ]);

        self::assertResponse([
            [
                'data' => ['hero' => new \stdClass()],
                'pending' => [
                    ['id' => '0', 'path' => ['hero']],
                    ['id' => '1', 'path' => ['hero']],
                ],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '1',
                    ],
                ],
                'completed' => [
                    ['id' => '1'],
                    [
                        'id' => '0',
                        'errors' => [
                            [
                                'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
                                'locations' => [['line' => 6, 'column' => 13]],
                                'path' => ['hero', 'nonNullName'],
                            ],
                        ],
                    ],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    /** Verified against GraphQL.js, which has no such test. */
    public function testFailsANestedFragmentWithItsOwnFieldBecauseOfASharedFailure(): void
    {
        $query = '
      query {
        hero {
          ... @defer {
            nonNullName
          }
          ... @defer {
            name
            ... @defer {
              id
              nonNullName
            }
          }
        }
      }
    ';

        $result = $this->complete($query, [
            'hero' => ['nonNullName' => null] + self::HERO,
        ]);

        $error = [
            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
            'locations' => [
                ['line' => 5, 'column' => 13],
                ['line' => 11, 'column' => 15],
            ],
            'path' => ['hero', 'nonNullName'],
        ];
        self::assertResponse([
            [
                'data' => ['hero' => new \stdClass()],
                'pending' => [
                    ['id' => '0', 'path' => ['hero']],
                    ['id' => '1', 'path' => ['hero']],
                ],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '2', 'path' => ['hero']]],
                'incremental' => [
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '1',
                    ],
                ],
                'completed' => [
                    ['id' => '0', 'errors' => [$error]],
                    ['id' => '1'],
                    ['id' => '2', 'errors' => [$error]],
                ],
                'hasNext' => false,
            ],
        ], $result);
    }

    public function testSendsEachFragmentInItsOwnPayload(): void
    {
        $query = '
      query {
        hero {
          ... @defer(label: "A") {
            id
          }
          ... @defer(label: "B") {
            name
          }
        }
      }
    ';

        $payloads = $this->start($query, ['hero' => self::HERO]);

        $payloads->assertPayloads([
            [
                'incremental' => [
                    [
                        'data' => ['id' => '1'],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '1']],
                'hasNext' => false,
            ],
        ]);
        $payloads->assertFinished();
    }

    public function testSendsFragmentsThatBecomeCompleteTogetherInOnePayload(): void
    {
        $query = '
      query {
        hero {
          ... @defer(label: "A") {
            id
            name
          }
          ... @defer(label: "B") {
            name
          }
        }
      }
    ';

        $payloads = $this->start($query, ['hero' => self::HERO]);

        $payloads->assertPayloads([
            [
                'incremental' => [
                    [
                        'data' => ['id' => '1'],
                        'id' => '0',
                    ],
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0'], ['id' => '1']],
                'hasNext' => false,
            ],
        ]);
        $payloads->assertFinished();
    }

    public function testAnnouncesNestedFragmentsInThePayloadThatCompletesTheirParent(): void
    {
        $query = '
      query {
        hero {
          ... @defer(label: "A") {
            id
          }
          ... @defer(label: "B") {
            friends {
              name
              ... @defer(label: "C") {
                id
              }
            }
          }
        }
      }
    ';

        $payloads = $this->start($query, [
            'hero' => ['friends' => array_slice(self::HERO['friends'], 0, 2)] + self::HERO,
        ]);

        $payloads->assertPayloads([
            [
                'incremental' => [
                    [
                        'data' => ['id' => '1'],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => true,
            ],
            [
                'pending' => [
                    ['id' => '2', 'path' => ['hero', 'friends', 0], 'label' => 'C'],
                    ['id' => '3', 'path' => ['hero', 'friends', 1], 'label' => 'C'],
                ],
                'incremental' => [
                    [
                        'data' => ['friends' => [['name' => 'Han'], ['name' => 'Leia']]],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '1']],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['id' => '2'],
                        'id' => '2',
                    ],
                ],
                'completed' => [['id' => '2']],
                'hasNext' => true,
            ],
            [
                'incremental' => [
                    [
                        'data' => ['id' => '3'],
                        'id' => '3',
                    ],
                ],
                'completed' => [['id' => '3']],
                'hasNext' => false,
            ],
        ]);
        $payloads->assertFinished();
    }

    public function testSendsAFailedFragmentInItsOwnPayload(): void
    {
        $query = '
      query {
        hero {
          ... @defer {
            nonNullName
          }
          ... @defer {
            name
            ... @defer {
              id
              nonNullName
            }
          }
        }
      }
    ';

        $payloads = $this->start($query, [
            'hero' => ['nonNullName' => null] + self::HERO,
        ]);

        $error = [
            'message' => 'Cannot return null for non-nullable field "Hero.nonNullName".',
            'locations' => [
                ['line' => 5, 'column' => 13],
                ['line' => 11, 'column' => 15],
            ],
            'path' => ['hero', 'nonNullName'],
        ];
        $payloads->assertPayloads([
            [
                'completed' => [['id' => '0', 'errors' => [$error]]],
                'hasNext' => true,
            ],
            [
                'pending' => [['id' => '2', 'path' => ['hero']]],
                'incremental' => [
                    [
                        'data' => ['name' => 'Luke'],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '1']],
                'hasNext' => true,
            ],
            [
                'completed' => [['id' => '2', 'errors' => [$error]]],
                'hasNext' => false,
            ],
        ]);
        $payloads->assertFinished();
    }

    /**
     * There is no `AbortSignal`, a consumer cancels by not iterating the results.
     *
     * @see it('should stop deferred execution when aborted')
     * @see it('cancels pending deferred execution groups')
     */
    public function testDoesNotExecuteDeferredFieldsUnlessTheResultsAreIterated(): void
    {
        $query = '
      query {
        todo {
          id
          ... on Todo @defer {
            author {
              id
            }
          }
        }
      }
    ';

        $authorCalls = self::callLog();
        $payloads = $this->start(
            $query,
            [
                'todo' => static fn (): Deferred => new Deferred(static fn (): array => [
                    'id' => '1',
                    'author' => static function () use ($authorCalls): array {
                        $authorCalls[] = 'author';

                        return ['id' => '2'];
                    },
                ]),
            ],
            BuildSchema::build(self::CANCELLATION_SCHEMA)
        );

        IncrementalResponse::assertSamePayload([
            'data' => ['todo' => ['id' => '1']],
            'pending' => [['id' => '0', 'path' => ['todo']]],
            'hasNext' => true,
        ], $payloads->initialResult);

        unset($payloads);
        SyncPromiseQueue::run();
        self::assertCount(0, $authorCalls);
    }

    /** @see it('should stop deferred execution when aborted mid-execution') */
    public function testStopsExecutingDeferredFieldsWhenTheConsumerStopsIterating(): void
    {
        $query = '
      query {
        todo {
          id
          ... @defer(label: "Items") {
            items
          }
          ... @defer(label: "Author") {
            author {
              id
            }
          }
        }
      }
    ';

        $authorCalls = self::callLog();
        $payloads = $this->start(
            $query,
            [
                'todo' => [
                    'id' => '1',
                    'items' => ['a'],
                    'author' => static function () use ($authorCalls): array {
                        $authorCalls[] = 'author';

                        return ['id' => '2'];
                    },
                ],
            ],
            BuildSchema::build(self::CANCELLATION_SCHEMA)
        );

        $payloads->assertPayloads([
            [
                'incremental' => [
                    [
                        'data' => ['items' => ['a']],
                        'id' => '0',
                    ],
                ],
                'completed' => [['id' => '0']],
                'hasNext' => true,
            ],
        ]);

        unset($payloads);
        SyncPromiseQueue::run();
        self::assertCount(0, $authorCalls);
    }

    /**
     * @see it('should ignore deferred payloads resolved after cancellation')
     * @see it('should ignore deferred errors after cancellation')
     *
     * @dataProvider provideRejectLate
     */
    public function testIgnoresDeferredFieldsSettledAfterTheConsumerStoppedIterating(bool $rejectLate): void
    {
        $query = '
      query {
        todo {
          id
          ... @defer(label: "Author") {
            author {
              id
            }
          }
          ... @defer(label: "Items") {
            items
          }
        }
      }
    ';

        $author = new SyncPromise();
        $authorCalls = self::callLog();
        $payloads = $this->start(
            $query,
            [
                'todo' => [
                    'id' => 'todo',
                    'items' => ['a'],
                    'author' => static function () use ($authorCalls, $author): SyncPromise {
                        $authorCalls[] = 'author';

                        return $author;
                    },
                ],
            ],
            BuildSchema::build(self::CANCELLATION_SCHEMA)
        );

        $payloads->assertPayloads([
            [
                'incremental' => [
                    [
                        'data' => ['items' => ['a']],
                        'id' => '1',
                    ],
                ],
                'completed' => [['id' => '1']],
                'hasNext' => true,
            ],
        ]);
        self::assertCount(1, $authorCalls);

        unset($payloads);
        if ($rejectLate) {
            $author->reject(new UserError('late failure'));
        } else {
            $author->resolve(['id' => 'author']);
        }

        SyncPromiseQueue::run();
        self::assertCount(1, $authorCalls);
    }

    /** @return iterable<string, array{bool}> */
    public static function provideRejectLate(): iterable
    {
        yield 'resolve late' => [false];
        yield 'reject late' => [true];
    }

    /** @return \ArrayObject<int, string> The names of the resolvers that were called */
    private static function callLog(): \ArrayObject
    {
        return new \ArrayObject();
    }

    /**
     * @param array<string, mixed> $rootValue
     *
     * @throws \Exception
     * @throws \JsonException
     * @throws SyntaxError
     */
    private function execute(string $query, array $rootValue, ?Schema $schema = null): Promise
    {
        return IncrementalExecutor::create(
            new SyncPromiseAdapter(),
            $schema ?? BuildSchema::build(self::SCHEMA),
            Parser::parse($query),
            $rootValue,
            null,
            [],
            null,
            Executor::getDefaultFieldResolver()
        )->doExecute();
    }

    /**
     * @param array<string, mixed> $rootValue
     *
     * @throws \Exception
     * @throws \JsonException
     * @throws InvariantViolation
     * @throws SyntaxError
     *
     * @return ExecutionResult|ExperimentalIncrementalExecutionResults
     */
    private function complete(string $query, array $rootValue = ['hero' => self::HERO])
    {
        return (new SyncPromiseAdapter())->wait($this->execute($query, $rootValue));
    }

    /**
     * @param array<string, mixed> $rootValue
     *
     * @throws \Exception
     * @throws \JsonException
     * @throws InvariantViolation
     * @throws SyntaxError
     */
    private function start(string $query, array $rootValue, ?Schema $schema = null): IncrementalResponse
    {
        return self::incrementalResponse($this->execute($query, $rootValue, $schema));
    }

    /** @throws InvariantViolation */
    private static function incrementalResponse(Promise $promise): IncrementalResponse
    {
        $result = (new SyncPromiseAdapter())->wait($promise);
        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $result);

        return new IncrementalResponse($result);
    }

    /**
     * @param array<mixed> $expected A single result, or the initial result followed by the other payloads
     * @param ExecutionResult|ExperimentalIncrementalExecutionResults $result
     *
     * @throws \JsonException
     */
    private static function assertResponse(array $expected, $result): void
    {
        if (! isset($expected[0])) {
            self::assertInstanceOf(ExecutionResult::class, $result);
            $actual = ['data' => $result->data];
            if ($result->errors !== []) {
                $actual['errors'] = $result->errors;
            }

            IncrementalResponse::assertSamePayload($expected, IncrementalResponse::toArray($actual));

            return;
        }

        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $result);
        $response = new IncrementalResponse($result);
        $initialResult = array_shift($expected);
        IncrementalResponse::assertSamePayload($initialResult, $response->initialResult);
        foreach ($expected as $payload) {
            $response->assertNext($payload);
        }

        $response->assertFinished();
    }
}
