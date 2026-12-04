<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Non-ignorable architectural barrier for industry verticals (`E9.1` §3 Step 5.1):
 * 1. Forbids `extends Packman\*`, `extends FlexCrm\Modules\*`, and cross-vertical `extends` inside `modules/verticals/**`.
 * 2. Forbids cross-vertical `use` / FQCN imports (`Vertical:<A> -> Vertical:<B>`) and core-to-vertical imports.
 * 3. Forbids vertical-leakage literals (`'cns_object'`, `'vertical_object'`, `'vertical_record'`, `'cns.*'`) inside `modules/{crm,files,messenger,feed,ai}/**`.
 * 4. Forbids `float` / `double` types, literals, and casts inside domain/application calculations of `modules/verticals/**`.
 *
 * @implements Rule<Node>
 */
final class ForbidVerticalInheritanceAndCrossImportRule implements Rule
{
    public const string ID_INHERITANCE = 'flexcrm.vertical.forbiddenInheritance';
    public const string ID_CROSS_IMPORT = 'flexcrm.vertical.crossVerticalImport';
    public const string ID_CORE_LITERAL = 'flexcrm.vertical.coreCnsLiteral';
    public const string ID_VERTICAL_FLOAT = 'flexcrm.vertical.noFloatInCalculations';

    /**
     * Exact repo-relative pre-Phase-09 files scheduled for cutover in E8.4/E8.5/E9.2/E10.
     * Matched strictly against real workspace paths so test fixtures and all new files fail closed.
     *
     * @var array<string, true>
     */
    private const array PRE_REMEDIATION_LEGACY_FILES = [
        'modules/verticals/Construction/src/Domain/ConstructionVerticalModule.php' => true,
        'modules/crm/VerticalHost/src/Infrastructure/OfficeFilesHoldCheckAdapter.php' => true,
        'modules/crm/Access/src/Application/Validation/AccessCheckValidator.php' => true,
        'modules/files/DocumentVault/src/Domain/Guards/FlexCrmDrivePermissionGuard.php' => true,
        'modules/files/DocumentVault/src/Infrastructure/Vaulter/FilesAclBindings.php' => true,
        'modules/files/DocumentVault/src/Infrastructure/Wire/FetchEntityAclSnapshot.php' => true,
        'modules/files/DocumentVault/src/Infrastructure/Persistence/Repositories/PgEntityAclProjectionRepository.php' => true,
        'modules/files/DocumentVault/src/Infrastructure/Persistence/Schema/AclProjectionSchema.php' => true,
        'modules/files/DocumentVault/src/Infrastructure/Persistence/Models/ConstructionObjectReference.php' => true,
        'modules/files/DocumentVault/src/Infrastructure/Consumers/FilesEntityAclConsumer.php' => true,
        'modules/messenger/Messenger/src/Domain/EntityDiscussions/EntityReference.php' => true,
        'modules/messenger/Messenger/src/Infrastructure/Repositories/EntityDiscussions/EntityDiscussionsSchema.php' => true,
        'modules/messenger/Messenger/src/Infrastructure/Access/WireEntityAclAuthority.php' => true,
        'modules/feed/Audit/src/Domain/AuditEventNames.php' => true,
        'modules/ai/ExternalEgress/src/Infrastructure/Proxyma/ConstructionOwnerAuthority.php' => true,
    ];

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $filePath = str_replace('\\', '/', $scope->getFile());
        if ($this->isTestOrMigrationPath($filePath) || $this->isPinnedLegacyFile($filePath)) {
            return [];
        }

        $isVerticalPath = str_contains($filePath, '/modules/verticals/');
        $isCoreModulePath = preg_match('~/modules/(?:crm|files|messenger|feed|ai|notifications|audit)/~', $filePath) === 1;

        if (! $isVerticalPath && ! $isCoreModulePath) {
            return [];
        }

        $errors = [];

        if ($isVerticalPath) {
            $ownerVertical = $this->extractVerticalName($filePath, $scope->getNamespace() ?? '');

            if ($node instanceof Node\Stmt\Class_ && $node->extends !== null) {
                $parentName = ltrim($scope->resolveName($node->extends), '\\');
                if (
                    str_starts_with($parentName, 'Packman\\')
                    || str_starts_with($parentName, 'FlexCrm\\Modules\\')
                    || ($ownerVertical !== null
                        && str_starts_with($parentName, 'FlexCrm\\Verticals\\')
                        && ! str_starts_with($parentName, 'FlexCrm\\Verticals\\'.$ownerVertical.'\\'))
                ) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Vertical class must use pure Ring 1 composition and cannot extend "%s".',
                        $parentName,
                    ))
                        ->line($node->getStartLine())
                        ->identifier(self::ID_INHERITANCE)
                        ->nonIgnorable()
                        ->build();
                }
            }

            if ($node instanceof Node\Stmt\UseUse && $ownerVertical !== null) {
                $imported = ltrim($node->name->toString(), '\\');
                if (
                    str_starts_with($imported, 'FlexCrm\\Verticals\\')
                    && ! str_starts_with($imported, 'FlexCrm\\Verticals\\'.$ownerVertical.'\\')
                    && $imported !== 'FlexCrm\\Verticals\\'.$ownerVertical
                ) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Cross-vertical import "%s" inside vertical "%s" is forbidden; exchange via Ring 1 Outbox events only.',
                        $imported,
                        $ownerVertical,
                    ))
                        ->line($node->getStartLine())
                        ->identifier(self::ID_CROSS_IMPORT)
                        ->nonIgnorable()
                        ->build();
                }
            }

            if ($node instanceof Node\Name\FullyQualified && $ownerVertical !== null) {
                $fqcn = ltrim($node->toString(), '\\');
                if (
                    str_starts_with($fqcn, 'FlexCrm\\Verticals\\')
                    && ! str_starts_with($fqcn, 'FlexCrm\\Verticals\\'.$ownerVertical.'\\')
                ) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Cross-vertical reference "%s" inside vertical "%s" is forbidden.',
                        $fqcn,
                        $ownerVertical,
                    ))
                        ->line($node->getStartLine())
                        ->identifier(self::ID_CROSS_IMPORT)
                        ->nonIgnorable()
                        ->build();
                }
            }

            if ($this->isVerticalCalculationScope($filePath)) {
                if ($node instanceof Node\Identifier && strtolower($node->name) === 'float') {
                    $errors[] = RuleErrorBuilder::message(
                        'Type `float` is forbidden in vertical calculations; use integer minor units, fixed-scale decimal strings, or Brick\\Math.',
                    )
                        ->line($node->getStartLine())
                        ->identifier(self::ID_VERTICAL_FLOAT)
                        ->nonIgnorable()
                        ->build();
                } elseif ($node instanceof Node\Scalar\Float_) {
                    $errors[] = RuleErrorBuilder::message(
                        'Floating-point literal is forbidden in vertical calculations; use integer minor units or exact decimal strings.',
                    )
                        ->line($node->getStartLine())
                        ->identifier(self::ID_VERTICAL_FLOAT)
                        ->nonIgnorable()
                        ->build();
                } elseif ($node instanceof Node\Expr\Cast\Double) {
                    $errors[] = RuleErrorBuilder::message(
                        'Cast `(float)` / `(double)` is forbidden in vertical calculations.',
                    )
                        ->line($node->getStartLine())
                        ->identifier(self::ID_VERTICAL_FLOAT)
                        ->nonIgnorable()
                        ->build();
                } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                    $fn = strtolower($node->name->getLast());
                    if ($fn === 'floatval' || $fn === 'doubleval') {
                        $errors[] = RuleErrorBuilder::message(sprintf(
                            'Function `%s()` is forbidden in vertical calculations.',
                            $fn,
                        ))
                            ->line($node->getStartLine())
                            ->identifier(self::ID_VERTICAL_FLOAT)
                            ->nonIgnorable()
                            ->build();
                    }
                }
            }
        }

        if ($isCoreModulePath) {
            if ($node instanceof Node\Stmt\UseUse) {
                $imported = ltrim($node->name->toString(), '\\');
                if (str_starts_with($imported, 'FlexCrm\\Verticals\\')) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Core module cannot import vertical namespace "%s".',
                        $imported,
                    ))
                        ->line($node->getStartLine())
                        ->identifier(self::ID_CROSS_IMPORT)
                        ->nonIgnorable()
                        ->build();
                }
            }

            if ($node instanceof Node\Scalar\String_) {
                if ($this->isForbiddenCoreVerticalLiteral($node->value)) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Forbidden hardcoded vertical literal "%s" inside core module; route via EntityTypeContributor / VerticalHost.',
                        $node->value,
                    ))
                        ->line($node->getStartLine())
                        ->identifier(self::ID_CORE_LITERAL)
                        ->nonIgnorable()
                        ->build();
                }
            }
        }

        return $errors;
    }

    /**
     * Pure token-based analyzer mirroring `processNode()` for standalone unit verification
     * even in minimal environments without PHPStan's container runtime.
     *
     * @return list<array{identifier: string, message: string, line: int, nonIgnorable: bool}>
     */
    #[\NoDiscard]
    public function inspectSource(string $virtualFilePath, string $phpCode): array
    {
        $normPath = str_replace('\\', '/', $virtualFilePath);
        if ($this->isTestOrMigrationPath($normPath) || $this->isPinnedLegacyFile($normPath)) {
            return [];
        }

        $isVerticalPath = str_contains($normPath, '/modules/verticals/');
        $isCoreModulePath = preg_match('~/modules/(?:crm|files|messenger|feed|ai|notifications|audit)/~', $normPath) === 1;

        if (! $isVerticalPath && ! $isCoreModulePath) {
            return [];
        }

        $tokens = token_get_all($phpCode);
        $count = count($tokens);
        $namespace = '';
        /** @var array<string, string> $useAliases */
        $useAliases = [];
        $violations = [];

        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (! is_array($tok)) {
                continue;
            }

            if ($tok[0] === T_NAMESPACE) {
                [$ns, $nextIdx] = $this->readQualifiedName($tokens, $i + 1);
                $namespace = ltrim($ns, '\\');
                $i = $nextIdx;

                continue;
            }

            if ($tok[0] === T_USE) {
                $line = $tok[2];
                [$imported, $nextIdx, $alias] = $this->readUseClause($tokens, $i + 1);
                $i = $nextIdx;
                if ($imported !== '') {
                    $cleanImport = ltrim($imported, '\\');
                    $useAliases[$alias] = $cleanImport;

                    if ($isVerticalPath) {
                        $owner = $this->extractVerticalName($normPath, $namespace);
                        if (
                            $owner !== null
                            && str_starts_with($cleanImport, 'FlexCrm\\Verticals\\')
                            && ! str_starts_with($cleanImport, 'FlexCrm\\Verticals\\'.$owner.'\\')
                            && $cleanImport !== 'FlexCrm\\Verticals\\'.$owner
                        ) {
                            $violations[] = [
                                'identifier' => self::ID_CROSS_IMPORT,
                                'message' => sprintf('Cross-vertical import "%s" inside vertical "%s" is forbidden.', $cleanImport, $owner),
                                'line' => $line,
                                'nonIgnorable' => true,
                            ];
                        }
                    }

                    if ($isCoreModulePath && str_starts_with($cleanImport, 'FlexCrm\\Verticals\\')) {
                        $violations[] = [
                            'identifier' => self::ID_CROSS_IMPORT,
                            'message' => sprintf('Core module cannot import vertical namespace "%s".', $cleanImport),
                            'line' => $line,
                            'nonIgnorable' => true,
                        ];
                    }
                }

                continue;
            }

            if ($isVerticalPath && $tok[0] === T_EXTENDS) {
                $line = $tok[2];
                [$rawParent, $nextIdx] = $this->readQualifiedName($tokens, $i + 1);
                $i = $nextIdx;
                $resolvedParent = $this->resolveParentFqcn($rawParent, $namespace, $useAliases);
                $owner = $this->extractVerticalName($normPath, $namespace);

                if (
                    str_starts_with($resolvedParent, 'Packman\\')
                    || str_starts_with($resolvedParent, 'FlexCrm\\Modules\\')
                    || ($owner !== null
                        && str_starts_with($resolvedParent, 'FlexCrm\\Verticals\\')
                        && ! str_starts_with($resolvedParent, 'FlexCrm\\Verticals\\'.$owner.'\\'))
                ) {
                    $violations[] = [
                        'identifier' => self::ID_INHERITANCE,
                        'message' => sprintf('Vertical class must use pure Ring 1 composition and cannot extend "%s".', $resolvedParent),
                        'line' => $line,
                        'nonIgnorable' => true,
                    ];
                }

                continue;
            }

            if ($isVerticalPath && $this->isVerticalCalculationScope($normPath)) {
                if (
                    $tok[0] === T_DNUMBER
                    || $tok[0] === T_DOUBLE_CAST
                    || ($tok[0] === T_STRING && in_array(strtolower($tok[1]), ['float', 'floatval', 'doubleval'], true))
                ) {
                    $violations[] = [
                        'identifier' => self::ID_VERTICAL_FLOAT,
                        'message' => 'Floating-point type, literal, or cast is forbidden in vertical calculations.',
                        'line' => $tok[2],
                        'nonIgnorable' => true,
                    ];
                }
            }

            if ($isCoreModulePath && $tok[0] === T_CONSTANT_ENCAPSED_STRING) {
                $unquoted = substr($tok[1], 1, -1);
                if ($this->isForbiddenCoreVerticalLiteral($unquoted)) {
                    $violations[] = [
                        'identifier' => self::ID_CORE_LITERAL,
                        'message' => sprintf('Forbidden hardcoded vertical literal "%s" inside core module.', $unquoted),
                        'line' => $tok[2],
                        'nonIgnorable' => true,
                    ];
                }
            }
        }

        return $violations;
    }

    private function isForbiddenCoreVerticalLiteral(string $value): bool
    {
        $trimmed = trim($value);
        if (in_array(strtolower($trimmed), ['cns_object', 'vertical_object', 'vertical_record'], true)) {
            return true;
        }

        return preg_match('/\Acns\.[A-Za-z0-9_.*]+\z/i', $trimmed) === 1;
    }

    private function extractVerticalName(string $normPath, string $namespace): ?string
    {
        if (preg_match('~/modules/verticals/([^/]+)/~', $normPath, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/\AFlexCrm\\\\Verticals\\\\([^\\\\]+)/', $namespace, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function isVerticalCalculationScope(string $normPath): bool
    {
        return str_contains($normPath, '/Domain/')
            || str_contains($normPath, '/Application/')
            || str_contains($normPath, '/src/');
    }

    private function isTestOrMigrationPath(string $normPath): bool
    {
        return str_contains($normPath, '/tests/')
            || str_ends_with($normPath, 'Test.php')
            || str_contains($normPath, '/database/migrations/')
            || str_contains($normPath, '/migrations/');
    }

    private function isPinnedLegacyFile(string $filePath): bool
    {
        $repoRoot = realpath(dirname(__DIR__, 3));
        if (! is_string($repoRoot)) {
            return false;
        }

        $realCandidate = realpath($filePath);
        if (! is_string($realCandidate)) {
            return false;
        }

        $normRoot = rtrim(str_replace('\\', '/', $repoRoot), '/').'/';
        $normCandidate = str_replace('\\', '/', $realCandidate);
        if (! str_starts_with($normCandidate, $normRoot)) {
            return false;
        }

        $rel = substr($normCandidate, strlen($normRoot));

        return isset(self::PRE_REMEDIATION_LEGACY_FILES[$rel]);
    }

    /**
     * @param list<string|array{0:int,1:string,2:int}> $tokens
     * @return array{0: string, 1: int}
     */
    private function readQualifiedName(array $tokens, int $startIdx): array
    {
        $count = count($tokens);
        $parts = '';
        $i = $startIdx;

        for (; $i < $count; ++$i) {
            $t = $tokens[$i];
            if (is_array($t) && $t[0] === T_WHITESPACE) {
                if ($parts !== '') {
                    break;
                }

                continue;
            }
            if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                $parts .= $t[1];

                continue;
            }
            break;
        }

        return [$parts, $i];
    }

    /**
     * @param list<string|array{0:int,1:string,2:int}> $tokens
     * @return array{0: string, 1: int, 2: string}
     */
    private function readUseClause(array $tokens, int $startIdx): array
    {
        $count = count($tokens);
        $name = '';
        $alias = '';
        $inAlias = false;
        $i = $startIdx;

        for (; $i < $count; ++$i) {
            $t = $tokens[$i];
            if ($t === ';' || $t === '{') {
                break;
            }
            if (! is_array($t)) {
                continue;
            }
            if ($t[0] === T_FUNCTION || $t[0] === T_CONST) {
                return ['', $i, ''];
            }
            if ($t[0] === T_AS) {
                $inAlias = true;

                continue;
            }
            if (in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                if ($inAlias) {
                    $alias .= $t[1];
                } else {
                    $name .= $t[1];
                }
            }
        }

        if ($alias === '' && $name !== '') {
            $segments = explode('\\', trim($name, '\\'));
            $alias = (string) end($segments);
        }

        return [$name, $i, $alias];
    }

    /**
     * @param array<string, string> $useAliases
     */
    private function resolveParentFqcn(string $rawParent, string $namespace, array $useAliases): string
    {
        if ($rawParent === '') {
            return '';
        }
        if (str_starts_with($rawParent, '\\')) {
            return ltrim($rawParent, '\\');
        }
        $segments = explode('\\', $rawParent);
        $first = $segments[0];
        if (isset($useAliases[$first])) {
            $segments[0] = $useAliases[$first];

            return implode('\\', $segments);
        }

        return $namespace !== '' ? $namespace.'\\'.$rawParent : $rawParent;
    }
}
