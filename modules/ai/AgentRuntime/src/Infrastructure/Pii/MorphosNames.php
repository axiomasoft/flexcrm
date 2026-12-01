<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Pii;

use function morphos\Russian\getNameCases;
use function morphos\Russian\inflectName;

final class MorphosNames implements \FlexCrm\Modules\AgentRuntime\Application\Ports\NameMorphology
{
    private const CASES = [
        'nominative' => 'nom', 'genitive' => 'gen', 'dative' => 'dat',
        'accusative' => 'acc', 'ablative' => 'ins', 'prepositional' => 'prep',
    ];

    /** @return array<string, string> */
    public function variants(#[\SensitiveParameter] string $name): array
    {
        $forms = [];
        foreach (getNameCases($name) ?: [] as $case => $value) {
            if (isset(self::CASES[$case])) {
                $forms[self::CASES[$case]] = $value;
            }
        }
        $words = explode(' ', $name);
        if (count($words) === 3) {
            $forms['init'] = $this->initials($name);
        }

        return $forms;
    }

    public function inflect(#[\SensitiveParameter] string $name, string $case): ?string
    {
        if ($case === 'init') {
            return count(explode(' ', $name)) === 3 ? $this->initials($name) : null;
        }
        $form = array_search($case, self::CASES, true);
        if ($form === false) {
            return null;
        }

        return inflectName($name, $form) ?: null;
    }

    private function initials(#[\SensitiveParameter] string $name): string
    {
        [$surname, $first, $middle] = explode(' ', $name);

        return $surname.' '.mb_substr($first, 0, 1).'.'.mb_substr($middle, 0, 1).'.';
    }
}
