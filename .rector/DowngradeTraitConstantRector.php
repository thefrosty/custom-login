<?php

declare(strict_types=1);

namespace TheFrosty\CustomLogin\Rector;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Trait_;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;
use function in_array;

/**
 * Downgrade PHP 8.2 constants in traits by removing them from the trait:
 * - **private** constants (e.g. wp-utilities 4's `Api\Hash::KEY_CONSTANT`) are inlined where the trait uses them
 *   (`self::NAME` / `static::NAME`);
 * - public and protected constants (e.g. wp-utilities 4.5's `Api\WpRemote::REST_HEADER_TOTAL`) are only removed:
 *   CopyTraitConstantsRector has already copied them into every class that uses the trait, so `Class::NAME` and the
 *   trait's own `self::NAME` (which resolves to the using class) keep working.
 */
final class DowngradeTraitConstantRector extends AbstractRector
{

    /**
     * Class references that point at the trait's own constants.
     */
    private const array SELF_REFERENCES = ['self', 'static'];

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [Trait_::class];
    }

    /**
     * @param Node $node A Trait_ (see getNodeTypes()).
     * @return Node|null
     */
    public function refactor(Node $node): ?Node
    {
        if (!$node instanceof Trait_) {
            return null;
        }

        /** @var array<string, Expr> $values Private constants, to inline. */
        $values = [];
        $removed = false;
        foreach ($node->stmts as $key => $statement) {
            if (!$statement instanceof ClassConst) {
                continue;
            }
            if ($statement->isPrivate()) {
                foreach ($statement->consts as $const) {
                    $values[$const->name->toString()] = $const->value;
                }
            }
            unset($node->stmts[$key]);
            $removed = true;
        }

        if (!$removed) {
            return null;
        }

        $node->stmts = array_values($node->stmts);
        if ($values === []) {
            return $node;
        }
        $this->traverseNodesWithCallable($node->stmts, static function (Node $fetch) use ($values): ?Expr {
            if (
                !$fetch instanceof ClassConstFetch ||
                !$fetch->class instanceof Name ||
                !in_array($fetch->class->toLowerString(), self::SELF_REFERENCES, true) ||
                !$fetch->name instanceof Identifier ||
                !isset($values[$fetch->name->toString()])
            ) {
                return null;
            }

            return clone $values[$fetch->name->toString()];
        });

        return $node;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Inline private trait constants, and remove all trait constants',
            [
                new CodeSample(
                    'trait Hash { private const KEY = "x"; public function key() { return self::KEY; } }',
                    'trait Hash { public function key() { return "x"; } }'
                ),
            ]
        );
    }
}
