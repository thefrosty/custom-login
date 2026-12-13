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
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;
use function array_values;
use function in_array;

/**
 * Downgrade PHP 8.2 constants in traits by removing them from the trait, after inlining **every** trait constant
 * (private, protected and public, e.g. wp-utilities' `Api\Hash::KEY_CONSTANT` and `Api\WpRemote::FILTER_TIMEOUT`)
 * where the trait itself uses it (`self::NAME` / `static::NAME`), so the trait's methods never depend on the using
 * class having the constant. That matters because the vendor/ classes aren't prefixed: another plugin's class (built
 * for PHP 8.2+, so without CopyTraitConstantsRector's copies) can end up using this downgraded trait.
 *
 * Public and protected constants also stay readable as `Class::NAME` on the classes this build processes:
 * CopyTraitConstantsRector has copied them into every class that uses the trait.
 */
final class DowngradeTraitConstantRector extends AbstractRector
{

    /**
     * Class references that point at the trait's own constants.
     */
    public const array SELF_REFERENCES = ['self', 'static'];

    /**
     * How deep constants may refer to each other (`A = self::B . '/x'`, `B = self::C`, …).
     */
    private const int MAX_NESTING = 5;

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

        /** @var array<string, Expr> $values Every trait constant, to inline. */
        $values = [];
        foreach ($node->stmts as $key => $statement) {
            if (!$statement instanceof ClassConst) {
                continue;
            }
            foreach ($statement->consts as $const) {
                $values[$const->name->toString()] = $const->value;
            }
            unset($node->stmts[$key]);
        }

        if ($values === []) {
            return null;
        }

        // A value can use another of the trait's constants (`ARGS = [self::PAGE => 1]`): resolve those first.
        for ($pass = 0; $pass < self::MAX_NESTING; $pass++) {
            foreach ($values as $name => $value) {
                $values[$name] = $this->inline($value, $values);
            }
        }

        $node->stmts = $this->inline(array_values($node->stmts), $values);

        return $node;
    }

    /**
     * Replace `self::NAME` / `static::NAME` fetches of the trait's constants with copies of their values.
     * @param Node|Node[] $nodes
     * @param array<string, Expr> $values
     * @return Node|Node[] The same shape as $nodes.
     */
    private function inline(Node|array $nodes, array $values): Node|array
    {
        $isNode = $nodes instanceof Node;
        $result = (new NodeTraverser(new class ($values) extends NodeVisitorAbstract {
            /**
             * @param array<string, Expr> $values
             */
            public function __construct(private readonly array $values)
            {
            }

            public function leaveNode(Node $node): ?Expr
            {
                if (
                    !$node instanceof ClassConstFetch ||
                    !$node->class instanceof Name ||
                    !in_array($node->class->toLowerString(), DowngradeTraitConstantRector::SELF_REFERENCES, true) ||
                    !$node->name instanceof Identifier ||
                    !isset($this->values[$node->name->toString()])
                ) {
                    return null;
                }

                $value = $this->values[$node->name->toString()];

                return (new NodeTraverser(new CloningVisitor()))->traverse([$value])[0];
            }
        }))->traverse($isNode ? [$nodes] : $nodes);

        return $isNode ? $result[0] : $result;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Inline trait constants where the trait uses them, and remove them from the trait',
            [
                new CodeSample(
                    'trait Remote { public const TIMEOUT = "x/timeout"; public function f() { return self::TIMEOUT; } }',
                    'trait Remote { public function f() { return "x/timeout"; } }'
                ),
            ]
        );
    }
}
