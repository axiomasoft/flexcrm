<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans hardcoded arrays or `match` expressions listing 2 or more business entity type slugs
 * outside `EntityTypeContributor` implementations (ADR-N11).
 *
 * @implements Rule<Node>
 */
final class NoHardcodedEntityTypeListRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.arch.hardcodedEntityTypeList';

    /** @var array<string, true> */
    private const array ENTITY_TYPE_SLUGS = [
        'deal' => true,
        'lead' => true,
        'contact' => true,
        'company' => true,
        'request' => true,
        'task' => true,
        'project' => true,
        'activity' => true,
        'quote' => true,
        'invoice' => true,
        'order' => true,
        'document' => true,
        'channel' => true,
        'post' => true,
        'poll' => true,
        'event' => true,
        'meeting' => true,
        'timesheet' => true,
        'workflow' => true,
        'smart_process' => true,
        'sales.deal' => true,
        'sales.lead' => true,
        'sales.contact' => true,
        'sales.company' => true,
        'sales.request' => true,
        'crm.deal' => true,
        'crm.lead' => true,
        'crm.contact' => true,
        'crm.company' => true,
        'crm.request' => true,
        'tasks.task' => true,
        'projects.project' => true,
        'calendar.event' => true,
        'files.document' => true,
        'messenger.channel' => true,
        'feed.post' => true,
        'construction.object' => true,
    ];

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof Array_ && ! $node instanceof Match_) {
            return [];
        }

        if ($this->isInsideEntityTypeContributor($scope)) {
            return [];
        }

        $matched = [];

        if ($node instanceof Array_) {
            foreach ($node->items as $item) {
                if ($item->value instanceof String_) {
                    $slug = strtolower(trim($item->value->value));
                    if (isset(self::ENTITY_TYPE_SLUGS[$slug])) {
                        $matched[$slug] = true;
                    }
                }
                if ($item->key instanceof String_) {
                    $slug = strtolower(trim($item->key->value));
                    if (isset(self::ENTITY_TYPE_SLUGS[$slug])) {
                        $matched[$slug] = true;
                    }
                }
            }
        } else {
            foreach ($node->arms as $arm) {
                foreach ($arm->conds ?? [] as $cond) {
                    if ($cond instanceof String_) {
                        $slug = strtolower(trim($cond->value));
                        if (isset(self::ENTITY_TYPE_SLUGS[$slug])) {
                            $matched[$slug] = true;
                        }
                    }
                }
            }
        }

        if (count($matched) < 2) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Hardcoded entity type list (%s) is forbidden outside EntityTypeContributor; resolve via EntityTypeRegistry (ADR-N11).',
                implode(', ', array_keys($matched)),
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }

    private function isInsideEntityTypeContributor(Scope $scope): bool
    {
        $classRef = $scope->getClassReflection();
        if ($classRef === null) {
            return false;
        }

        $name = $classRef->getName();
        if (str_ends_with($name, 'EntityTypeContributor') || str_ends_with($name, 'EntityTypeRegistry')) {
            return true;
        }

        foreach ($classRef->getInterfaces() as $iface) {
            if (str_ends_with($iface->getName(), 'EntityTypeContributor')) {
                return true;
            }
        }

        foreach ($classRef->getAttributes() as $attr) {
            $parts = explode('\\', ltrim($attr->getName(), '\\'));
            if (strtolower((string) end($parts)) === 'entitytypecontributor') {
                return true;
            }
        }

        return false;
    }
}
