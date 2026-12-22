<?php

declare(strict_types=1);

namespace TheFrosty\CustomLogin\Rector;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPStan\Reflection\ReflectionProvider;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;
use function array_filter;
use function array_splice;
use function array_values;
use function file_get_contents;
use function is_string;

/**
 * First pass of the trait-constant downgrade (PHP 8.2 constants in traits): copy every constant a class gets from
 * its traits (including traits those traits use) into the class itself, e.g. wp-utilities 4.5's public
 * `Api\WpRemote::REST_HEADER_TOTAL` into each class that uses `WpRemote`. `Class::CONST` reads, and the trait's own
 * `self::CONST` reads (which resolve to the using class), keep working once DowngradeTraitConstantRector removes the
 * constants from the trait.
 *
 * It runs on its own, before the main Rector run (`CUSTOM_LOGIN_RECTOR_PHASE=copy-trait-constants`, see rector.php),
 * because it reads each trait's source from disk, and the main run removes the constants from those files. The copies
 * keep their types and modifiers; the main run downgrades them like any other class constant.
 */
class CopyTraitConstantsRector extends AbstractRector
{

    /**
     * The environment variable that selects a Rector phase, and the value that runs this rule alone (see rector.php).
     */
    public const string ENV_PHASE = 'CUSTOM_LOGIN_RECTOR_PHASE';
    public const string PHASE = 'copy-trait-constants';

    /**
     * @param ReflectionProvider $reflectionProvider Finds the file each trait is declared in.
     */
    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    /**
     * @param Node $node A Class_ (see getNodeTypes()).
     * @return Node|null
     */
    public function refactor(Node $node): ?Node
    {
        if (!$node instanceof Class_ || $node->getTraitUses() === []) {
            return null;
        }

        $declared = [];
        foreach ($node->getConstants() as $classConst) {
            foreach ($classConst->consts as $const) {
                $declared[$const->name->toString()] = true;
            }
        }

        $copies = [];
        $seen = [];
        foreach ($node->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                foreach ($this->getTraitConstants($this->resolveName($trait), $seen) as $classConst) {
                    // A constant the class declares itself (or got from an earlier trait) wins.
                    $classConst->consts = array_values(array_filter(
                        $classConst->consts,
                        static fn(Node\Const_ $const): bool => !isset($declared[$const->name->toString()])
                    ));
                    if ($classConst->consts === []) {
                        continue;
                    }
                    foreach ($classConst->consts as $const) {
                        $declared[$const->name->toString()] = true;
                    }
                    $copies[] = $classConst;
                }
            }
        }

        if ($copies === []) {
            return null;
        }

        // After the class's own `use Trait;` statements.
        $position = 0;
        foreach ($node->stmts as $key => $statement) {
            if ($statement instanceof TraitUse) {
                $position = $key + 1;
            }
        }
        array_splice($node->stmts, $position, 0, $copies);

        return $node;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Copy the constants a class gets from its traits into the class',
            [
                new CodeSample(
                    'trait Remote { public const HEADER = "x-wp-total"; } class Widget { use Remote; }',
                    'trait Remote { public const HEADER = "x-wp-total"; } class Widget { use Remote; public const HEADER = "x-wp-total"; }'
                ),
            ]
        );
    }

    /**
     * The file a trait is declared in.
     * @param string $trait Fully qualified trait name.
     * @return string|null
     */
    protected function getTraitFileName(string $trait): ?string
    {
        if (!$this->reflectionProvider->hasClass($trait)) {
            return null;
        }
        $fileName = $this->reflectionProvider->getClass($trait)->getFileName();

        return is_string($fileName) ? $fileName : null;
    }

    /**
     * @param Name $name
     * @return string
     */
    private function resolveName(Name $name): string
    {
        return $name instanceof FullyQualified ? $name->toString() : (string)$this->getName($name);
    }

    /**
     * Copies of a trait's constants, and of the traits it uses, with fully qualified names (they move to another
     * file) and no attributes (positions or tokens from the trait's file).
     * @param string $trait Fully qualified trait name.
     * @param array<string, true> $seen Traits already read for this class.
     * @return list<ClassConst>
     */
    private function getTraitConstants(string $trait, array &$seen): array
    {
        if (isset($seen[$trait])) {
            return [];
        }
        $seen[$trait] = true;

        $fileName = $this->getTraitFileName($trait);
        $code = $fileName !== null ? file_get_contents($fileName) : false;
        $statements = is_string($code) ? (new ParserFactory())->createForNewestSupportedVersion()->parse($code) : null;
        if ($statements === null) {
            return [];
        }

        $traverser = new NodeTraverser(new NameResolver());
        $statements = $traverser->traverse($statements);
        $traitNode = (new NodeFinder())->findFirst(
            $statements,
            static fn(Node $node): bool => $node instanceof Trait_ &&
                $node->namespacedName?->toString() === $trait
        );
        if (!$traitNode instanceof Trait_) {
            return [];
        }

        $constants = [];
        foreach ($traitNode->stmts as $statement) {
            if ($statement instanceof ClassConst) {
                $constants[] = $this->copy($statement);
            } elseif ($statement instanceof TraitUse) {
                foreach ($statement->traits as $used) {
                    foreach ($this->getTraitConstants($used->toString(), $seen) as $constant) {
                        $constants[] = $constant;
                    }
                }
            }
        }

        return $constants;
    }

    /**
     * @param ClassConst $classConst
     * @return ClassConst
     */
    private function copy(ClassConst $classConst): ClassConst
    {
        $traverser = new NodeTraverser(new CloningVisitor(), new class extends NodeVisitorAbstract {
            public function enterNode(Node $node): ?Node
            {
                $node->setAttributes([]);

                return null;
            }
        });
        [$copy] = $traverser->traverse([$classConst]);

        return $copy;
    }
}
