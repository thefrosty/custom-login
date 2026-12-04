<?php

declare(strict_types=1);

namespace TheFrosty\CustomLogin\Rector;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\NodeFinder;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;
use function count;
use function in_array;
use function is_array;
use function strtolower;

/**
 * Downgrade PHP 8.4 property hooks that only announce a deprecation before assigning the value, e.g.
 * symfony/http-foundation 8.1's `public InputBag $query { set { trigger_deprecation(...); $this->query = $value; } }`,
 * or 8.2's `set { if (!self::$writingBags) { trigger_deprecation(...); } $this->query = $value; }`.
 * Removing such a hook keeps the property's behaviour (a plain typed property) and only drops the notice.
 * Any other hook (a `get` hook, or a `set` hook doing more than that, including an `if` whose condition could have
 * side effects) is left untouched, so it still fails the PHP 7.4 lint instead of silently changing behaviour.
 */
final class DowngradePropertyHooksRector extends AbstractRector
{

    /**
     * Functions a `set` hook may call (only to report a deprecation) and still be removed.
     */
    private const array NOTICE_FUNCTIONS = ['trigger_deprecation', 'trigger_error'];

    /**
     * The implicit parameter of a `set` hook.
     */
    private const string DEFAULT_VALUE_PARAMETER = 'value';

    /**
     * Nodes an `if` condition around a notice may contain: reads and operators only, nothing with side effects
     * (no calls, assignments, increments, `new`, …), so dropping the `if` with its notice changes nothing else.
     */
    private const array SIDE_EFFECT_FREE_CONDITION_NODES = [
        BinaryOp::class,
        BooleanNot::class,
        ClassConstFetch::class,
        ConstFetch::class,
        Identifier::class,
        Name::class,
        PropertyFetch::class,
        Scalar::class,
        StaticPropertyFetch::class,
        Variable::class,
        VarLikeIdentifier::class,
    ];

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [Property::class];
    }

    /**
     * @param Node $node A Property (see getNodeTypes()).
     * @return Node|null
     */
    public function refactor(Node $node): ?Node
    {
        if (!$node instanceof Property || $node->hooks === [] || count($node->props) !== 1) {
            return null;
        }

        $property = $node->props[0]->name->toString();
        foreach ($node->hooks as $hook) {
            if (!$this->isNoticeAndAssignSetHook($hook, $property)) {
                return null;
            }
        }

        $node->hooks = [];

        return $node;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Remove property hooks that only trigger a deprecation before assigning the value',
            [
                new CodeSample(
                    'public Bag $bag { set { trigger_deprecation("x", "1.0", "Deprecated."); $this->bag = $value; } }',
                    'public Bag $bag;'
                ),
            ]
        );
    }

    /**
     * Whether the hook is `set { <notice calls>; $this->property = $value; }`.
     * @param PropertyHook $hook
     * @param string $property
     * @return bool
     */
    private function isNoticeAndAssignSetHook(PropertyHook $hook, string $property): bool
    {
        if (strtolower($hook->name->toString()) !== 'set' || !is_array($hook->body) || $hook->body === []) {
            return false;
        }

        $parameter = $hook->params[0]->var->name ?? self::DEFAULT_VALUE_PARAMETER;
        $statements = $hook->body;
        $last = array_pop($statements);
        if (!$this->areNoticeStatements($statements)) {
            return false;
        }

        return $last instanceof Expression &&
            $last->expr instanceof Assign &&
            $last->expr->var instanceof PropertyFetch &&
            $last->expr->var->var instanceof Variable &&
            $last->expr->var->var->name === 'this' &&
            $last->expr->var->name instanceof Identifier &&
            $last->expr->var->name->toString() === $property &&
            $last->expr->expr instanceof Variable &&
            $last->expr->expr->name === $parameter;
    }

    /**
     * Whether the statement only reports a deprecation: a notice call, or an `if` (no `elseif`/`else`) with a
     * side-effect-free condition around notice statements.
     * @param Stmt $statement
     * @return bool
     */
    private function isNoticeStatement(Stmt $statement): bool
    {
        if ($statement instanceof If_) {
            return $statement->elseifs === [] &&
                $statement->else === null &&
                $statement->stmts !== [] &&
                $this->isSideEffectFree($statement->cond) &&
                $this->areNoticeStatements($statement->stmts);
        }

        return $statement instanceof Expression &&
            $statement->expr instanceof FuncCall &&
            $statement->expr->name instanceof Name &&
            in_array(strtolower($statement->expr->name->toString()), self::NOTICE_FUNCTIONS, true);
    }

    /**
     * Whether the expression only reads values (see SIDE_EFFECT_FREE_CONDITION_NODES).
     * @param Expr $expr
     * @return bool
     */
    private function isSideEffectFree(Expr $expr): bool
    {
        $unsafe = (new NodeFinder())->findFirst($expr, static function (Node $node): bool {
            foreach (self::SIDE_EFFECT_FREE_CONDITION_NODES as $class) {
                if ($node instanceof $class) {
                    return false;
                }
            }

            return true;
        });

        return $unsafe === null;
    }

    /**
     * @param Stmt[] $statements
     * @return bool
     */
    private function areNoticeStatements(array $statements): bool
    {
        foreach ($statements as $statement) {
            if (!$this->isNoticeStatement($statement)) {
                return false;
            }
        }

        return true;
    }
}
