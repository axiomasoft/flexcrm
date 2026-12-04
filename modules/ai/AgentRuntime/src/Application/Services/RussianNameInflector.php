<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Deterministic 6-case Russian personal name inflector (`nom, gen, dat, acc, ins, pre`)
 * and initials generator for Pass 1 of `PiiVaultGateway` (`03 §4.2`).
 *
 * Pure PHP implementation with zero external I/O or vendor layer dependency, running in < 0.05 ms
 * per full name so Pass 1 + Pass 2 masking stays well inside the `< 4 ms` SLA budget.
 */
final readonly class RussianNameInflector
{
    /** @var list<string> */
    public const array CASES = ['nom', 'gen', 'dat', 'acc', 'ins', 'pre'];

    /** @var array<string, array{gen: string, dat: string, acc: string, ins: string, pre: string}> */
    private const array IRREGULAR_FIRST_NAMES = [
        'павел' => ['gen' => 'Павла', 'dat' => 'Павлу', 'acc' => 'Павла', 'ins' => 'Павлом', 'pre' => 'Павле'],
        'пётр' => ['gen' => 'Петра', 'dat' => 'Петру', 'acc' => 'Петра', 'ins' => 'Петром', 'pre' => 'Петре'],
        'петр' => ['gen' => 'Петра', 'dat' => 'Петру', 'acc' => 'Петра', 'ins' => 'Петром', 'pre' => 'Петре'],
        'лев' => ['gen' => 'Льва', 'dat' => 'Льву', 'acc' => 'Льва', 'ins' => 'Львом', 'pre' => 'Льве'],
        'илья' => ['gen' => 'Ильи', 'dat' => 'Илье', 'acc' => 'Илью', 'ins' => 'Ильёй', 'pre' => 'Илье'],
        'никита' => ['gen' => 'Никиты', 'dat' => 'Никите', 'acc' => 'Никиту', 'ins' => 'Никитой', 'pre' => 'Никите'],
        'кузьма' => ['gen' => 'Кузьмы', 'dat' => 'Кузьме', 'acc' => 'Кузьму', 'ins' => 'Кузьмой', 'pre' => 'Кузьме'],
        'фома' => ['gen' => 'Фомы', 'dat' => 'Фоме', 'acc' => 'Фому', 'ins' => 'Фомой', 'pre' => 'Фоме'],
        'данила' => ['gen' => 'Данилы', 'dat' => 'Даниле', 'acc' => 'Данилу', 'ins' => 'Данилой', 'pre' => 'Даниле'],
        'лука' => ['gen' => 'Луки', 'dat' => 'Луке', 'acc' => 'Луку', 'ins' => 'Лукой', 'pre' => 'Луке'],
        'савва' => ['gen' => 'Саввы', 'dat' => 'Савве', 'acc' => 'Савву', 'ins' => 'Саввой', 'pre' => 'Савве'],
        'любовь' => ['gen' => 'Любови', 'dat' => 'Любови', 'acc' => 'Любовь', 'ins' => 'Любовью', 'pre' => 'Любови'],
    ];

    /** @var list<string> */
    private const array MALE_A_NAMES = [
        'илья',
        'никита',
        'кузьма',
        'фома',
        'данила',
        'лука',
        'савва',
    ];

    /** @var list<string> */
    private const array INDECLINABLE_SURNAME_SUFFIXES = [
        'енко',
        'око',
        'аго',
        'яго',
        'ово',
        'их',
        'ых',
        'ко',
    ];

    /**
     * Inflects a Russian full name (1, 2, or 3 words) across all 6 canonical cases.
     *
     * @return array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string}
     */
    #[\NoDiscard]
    public function inflectAllCases(#[\SensitiveParameter] string $fullName, ?string $gender = null): array
    {
        $normalized = $this->normalizeWhitespace($fullName);
        if ($normalized === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.pii_empty_person_name',
                detail: 'RussianNameInflector requires a non-empty personal name.',
                httpStatusOverride: 422,
            );
        }

        $parts = explode(' ', $normalized);
        $detectedGender = $gender === 'm' || $gender === 'f' ? $gender : $this->detectGender($parts);

        $forms = [
            'nom' => $normalized,
            'gen' => '',
            'dat' => '',
            'acc' => '',
            'ins' => '',
            'pre' => '',
        ];

        $partCases = $this->inflectParts($parts, $detectedGender);
        foreach (self::CASES as $case) {
            $assembled = [];
            foreach ($partCases as $casesForPart) {
                $assembled[] = $casesForPart[$case];
            }
            $forms[$case] = implode(' ', $assembled);
        }

        return $forms;
    }

    /**
     * Inflects a Russian full name to one specific grammatical case (`nom, gen, dat, acc, ins, pre`).
     */
    #[\NoDiscard]
    public function inflectCase(#[\SensitiveParameter] string $fullName, string $case, ?string $gender = null): string
    {
        if (! in_array($case, self::CASES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.pii_invalid_grammatical_case',
                detail: sprintf('Unsupported Russian grammatical case "%s".', $case),
                httpStatusOverride: 422,
            );
        }

        return $this->inflectAllCases($fullName, $gender)[$case];
    }

    /**
     * Builds a comprehensive lookup map of lowercase surface forms (all 6 cases of full FIO,
     * reversed order, surname+first, first+patronymic, and initials `Иванову И.И.` / `И.И. Иванову`)
     * mapped to their canonical grammatical case (`nom..pre`), sorted longest byte-length first.
     *
     * @return array<string, string>
     */
    #[\NoDiscard]
    public function buildLookupVariants(#[\SensitiveParameter] string $fullName, ?string $gender = null): array
    {
        $normalized = $this->normalizeWhitespace($fullName);
        if ($normalized === '') {
            return [];
        }

        $parts = explode(' ', $normalized);
        $detectedGender = $gender === 'm' || $gender === 'f' ? $gender : $this->detectGender($parts);
        $partCases = $this->inflectParts($parts, $detectedGender);

        /** @var array<string, string> $variants */
        $variants = [];

        // Priority order when two grammatical cases share an identical surface form (e.g. male gen/acc).
        $priorityOrder = ['nom', 'dat', 'gen', 'acc', 'ins', 'pre'];

        $register = static function (string $surface, string $case) use (&$variants): void {
            $key = mb_strtolower(trim($surface), 'UTF-8');
            if ($key !== '' && ! isset($variants[$key])) {
                $variants[$key] = $case;
            }
        };

        $count = count($partCases);

        if ($count === 3) {
            $surnameCases = $partCases[0];
            $firstCases = $partCases[1];
            $patronymicCases = $partCases[2];

            $firstInit = mb_substr($parts[1], 0, 1, 'UTF-8');
            $patInit = mb_substr($parts[2], 0, 1, 'UTF-8');

            foreach ($priorityOrder as $case) {
                $s = $surnameCases[$case];
                $f = $firstCases[$case];
                $p = $patronymicCases[$case];

                // 3-word forms
                $register($s.' '.$f.' '.$p, $case);
                $register($f.' '.$p.' '.$s, $case);

                // 2-word combinations
                $register($s.' '.$f, $case);
                $register($f.' '.$s, $case);
                $register($f.' '.$p, $case);

                // Initials combinations (inflected surname + initials)
                $register(sprintf('%s %s.%s.', $s, $firstInit, $patInit), $case);
                $register(sprintf('%s %s. %s.', $s, $firstInit, $patInit), $case);
                $register(sprintf('%s.%s. %s', $firstInit, $patInit, $s), $case);
                $register(sprintf('%s. %s. %s', $firstInit, $patInit, $s), $case);
                $register(sprintf('%s %s.', $s, $firstInit), $case);
                $register(sprintf('%s. %s', $firstInit, $s), $case);
            }
        } elseif ($count === 2) {
            $firstWordCases = $partCases[0];
            $secondWordCases = $partCases[1];
            $secondInit = mb_substr($parts[1], 0, 1, 'UTF-8');

            foreach ($priorityOrder as $case) {
                $w1 = $firstWordCases[$case];
                $w2 = $secondWordCases[$case];
                $register($w1.' '.$w2, $case);
                $register($w2.' '.$w1, $case);
                $register(sprintf('%s %s.', $w1, $secondInit), $case);
                $register(sprintf('%s. %s', $secondInit, $w1), $case);
            }
        } else {
            foreach ($priorityOrder as $case) {
                $register($partCases[0][$case], $case);
            }
        }

        // Longest surface form first so full FIO takes precedence over shorter sub-forms.
        uksort(
            $variants,
            static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b),
        );

        return $variants;
    }

    /**
     * @param list<string> $parts
     * @return list<array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string}>
     */
    private function inflectParts(array $parts, string $gender): array
    {
        $count = count($parts);
        if ($count === 1) {
            return [$this->inflectSurname($parts[0], $gender)];
        }

        if ($count === 2) {
            // Heuristic: if first word looks like a surname, treat as Surname + First; else First + Surname.
            if ($this->looksLikeSurname($parts[0])) {
                return [
                    $this->inflectSurname($parts[0], $gender),
                    $this->inflectFirstName($parts[1], $gender),
                ];
            }

            return [
                $this->inflectFirstName($parts[0], $gender),
                $this->inflectSurname($parts[1], $gender),
            ];
        }

        $result = [
            $this->inflectSurname($parts[0], $gender),
            $this->inflectFirstName($parts[1], $gender),
            $this->inflectPatronymic($parts[2], $gender),
        ];

        for ($i = 3; $i < $count; ++$i) {
            $result[] = $this->unchanged($parts[$i]);
        }

        return $result;
    }

    /**
     * @param list<string> $parts
     */
    private function detectGender(array $parts): string
    {
        if (count($parts) >= 3) {
            $patLower = mb_strtolower($parts[2], 'UTF-8');
            if (str_ends_with($patLower, 'вич') || str_ends_with($patLower, 'ич')) {
                return 'm';
            }
            if (str_ends_with($patLower, 'вна') || str_ends_with($patLower, 'чна') || str_ends_with($patLower, 'инична')) {
                return 'f';
            }
        }

        $firstLower = mb_strtolower($parts[0], 'UTF-8');
        if (
            str_ends_with($firstLower, 'ова')
            || str_ends_with($firstLower, 'ева')
            || str_ends_with($firstLower, 'ёва')
            || str_ends_with($firstLower, 'ина')
            || str_ends_with($firstLower, 'ына')
            || str_ends_with($firstLower, 'ская')
            || str_ends_with($firstLower, 'цкая')
            || str_ends_with($firstLower, 'ая')
            || str_ends_with($firstLower, 'яя')
        ) {
            return 'f';
        }
        if (
            str_ends_with($firstLower, 'ов')
            || str_ends_with($firstLower, 'ев')
            || str_ends_with($firstLower, 'ёв')
            || str_ends_with($firstLower, 'ин')
            || str_ends_with($firstLower, 'ын')
            || str_ends_with($firstLower, 'ский')
            || str_ends_with($firstLower, 'цкий')
            || str_ends_with($firstLower, 'ой')
            || str_ends_with($firstLower, 'ый')
            || str_ends_with($firstLower, 'ий')
        ) {
            return 'm';
        }

        $givenWord = count($parts) >= 2 ? mb_strtolower($parts[1], 'UTF-8') : $firstLower;
        if (in_array($givenWord, self::MALE_A_NAMES, true)) {
            return 'm';
        }
        if (str_ends_with($givenWord, 'а') || str_ends_with($givenWord, 'я')) {
            return 'f';
        }

        return 'm';
    }

    private function looksLikeSurname(string $word): bool
    {
        $lower = mb_strtolower($word, 'UTF-8');
        foreach (['ов', 'ев', 'ёв', 'ин', 'ын', 'ова', 'ева', 'ёва', 'ина', 'ына', 'ский', 'ская', 'цкий', 'цкая', 'енко', 'их', 'ых'] as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string}
     */
    private function inflectSurname(string $word, string $gender): array
    {
        if (str_contains($word, '-')) {
            $segments = explode('-', $word);
            $inflected = array_map(fn (string $seg): array => $this->inflectSurname($seg, $gender), $segments);
            $joined = ['nom' => $word, 'gen' => '', 'dat' => '', 'acc' => '', 'ins' => '', 'pre' => ''];
            foreach (self::CASES as $case) {
                $joined[$case] = implode('-', array_column($inflected, $case));
            }

            return $joined;
        }

        $lower = mb_strtolower($word, 'UTF-8');
        $len = mb_strlen($word, 'UTF-8');
        if ($len < 2) {
            return $this->unchanged($word);
        }

        foreach (self::INDECLINABLE_SURNAME_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return $this->unchanged($word);
            }
        }

        $last1 = mb_substr($lower, -1, 1, 'UTF-8');
        if (in_array($last1, ['о', 'е', 'и', 'у', 'ю', 'ы', 'э'], true)) {
            return $this->unchanged($word);
        }

        // Female possessive/standard surnames: -ова, -ева, -ёва, -ина, -ына
        if (
            str_ends_with($lower, 'ова')
            || str_ends_with($lower, 'ева')
            || str_ends_with($lower, 'ёва')
            || str_ends_with($lower, 'ина')
            || str_ends_with($lower, 'ына')
        ) {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'ой',
                'dat' => $stem.'ой',
                'acc' => $stem.'у',
                'ins' => $stem.'ой',
                'pre' => $stem.'ой',
            ];
        }

        // Female adjectival surnames: -ская, -цкая, -ая, -яя
        if (str_ends_with($lower, 'ая')) {
            $stem = mb_substr($word, 0, $len - 2, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'ой',
                'dat' => $stem.'ой',
                'acc' => $stem.'ую',
                'ins' => $stem.'ой',
                'pre' => $stem.'ой',
            ];
        }
        if (str_ends_with($lower, 'яя')) {
            $stem = mb_substr($word, 0, $len - 2, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'ей',
                'dat' => $stem.'ей',
                'acc' => $stem.'юю',
                'ins' => $stem.'ей',
                'pre' => $stem.'ей',
            ];
        }

        // Female surnames ending in consonants or soft sign are indeclinable in Russian.
        if ($gender === 'f' && $last1 !== 'а' && $last1 !== 'я') {
            return $this->unchanged($word);
        }

        // Male standard surnames: -ов, -ев, -ёв, -ин, -ын
        if (
            str_ends_with($lower, 'ов')
            || str_ends_with($lower, 'ев')
            || str_ends_with($lower, 'ёв')
            || str_ends_with($lower, 'ин')
            || str_ends_with($lower, 'ын')
        ) {
            return [
                'nom' => $word,
                'gen' => $word.'а',
                'dat' => $word.'у',
                'acc' => $word.'а',
                'ins' => $word.'ым',
                'pre' => $word.'е',
            ];
        }

        // Male adjectival surnames: -ский, -цкий, -ий, -ой, -ый
        if (str_ends_with($lower, 'ий') || str_ends_with($lower, 'ой') || str_ends_with($lower, 'ый')) {
            $stem = mb_substr($word, 0, $len - 2, 'UTF-8');
            $useIm = str_ends_with($lower, 'ий');

            return [
                'nom' => $word,
                'gen' => $stem.'ого',
                'dat' => $stem.'ому',
                'acc' => $stem.'ого',
                'ins' => $stem.($useIm ? 'им' : 'ым'),
                'pre' => $stem.'ом',
            ];
        }

        // Both genders: -а / -я (e.g. Чайка, Золя)
        if ($last1 === 'а') {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');
            $prev = mb_substr(mb_strtolower($stem, 'UTF-8'), -1, 1, 'UTF-8');
            $gen = in_array($prev, ['г', 'к', 'х', 'ж', 'ш', 'щ', 'ч'], true) ? 'и' : 'ы';
            $ins = in_array($prev, ['ж', 'ш', 'щ', 'ч', 'ц'], true) ? 'ей' : 'ой';

            return [
                'nom' => $word,
                'gen' => $stem.$gen,
                'dat' => $stem.'е',
                'acc' => $stem.'у',
                'ins' => $stem.$ins,
                'pre' => $stem.'е',
            ];
        }
        if ($last1 === 'я') {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');
            $isIya = str_ends_with($lower, 'ия');

            return [
                'nom' => $word,
                'gen' => $stem.'и',
                'dat' => $stem.($isIya ? 'и' : 'е'),
                'acc' => $stem.'ю',
                'ins' => $stem.'ей',
                'pre' => $stem.($isIya ? 'и' : 'е'),
            ];
        }

        // Male -й / -ь
        if ($last1 === 'й' || $last1 === 'ь') {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'я',
                'dat' => $stem.'ю',
                'acc' => $stem.'я',
                'ins' => $stem.'ем',
                'pre' => $stem.'е',
            ];
        }

        // Male consonant stem
        $ins = in_array($last1, ['ж', 'ш', 'щ', 'ч', 'ц'], true) ? 'ем' : 'ом';

        return [
            'nom' => $word,
            'gen' => $word.'а',
            'dat' => $word.'у',
            'acc' => $word.'а',
            'ins' => $word.$ins,
            'pre' => $word.'е',
        ];
    }

    /**
     * @return array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string}
     */
    private function inflectFirstName(string $word, string $gender): array
    {
        $lower = mb_strtolower($word, 'UTF-8');
        if (isset(self::IRREGULAR_FIRST_NAMES[$lower])) {
            $entry = self::IRREGULAR_FIRST_NAMES[$lower];

            return [
                'nom' => $word,
                'gen' => $entry['gen'],
                'dat' => $entry['dat'],
                'acc' => $entry['acc'],
                'ins' => $entry['ins'],
                'pre' => $entry['pre'],
            ];
        }

        $len = mb_strlen($word, 'UTF-8');
        if ($len < 2) {
            return $this->unchanged($word);
        }

        $last1 = mb_substr($lower, -1, 1, 'UTF-8');

        // Male -ий (Дмитрий -> Дмитрия / Дмитрию / Дмитрием / Дмитрии)
        if (str_ends_with($lower, 'ий')) {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'я',
                'dat' => $stem.'ю',
                'acc' => $stem.'я',
                'ins' => $stem.'ем',
                'pre' => $stem.'и',
            ];
        }

        // Male -й / -ь (Сергей, Алексей, Андрей, Игорь)
        if ($gender === 'm' && ($last1 === 'й' || $last1 === 'ь')) {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'я',
                'dat' => $stem.'ю',
                'acc' => $stem.'я',
                'ins' => $stem.'ем',
                'pre' => $stem.'е',
            ];
        }

        // Female -ия (Мария, Юлия, Наталия, Анастасия)
        if (str_ends_with($lower, 'ия')) {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'и',
                'dat' => $stem.'и',
                'acc' => $stem.'ю',
                'ins' => $stem.'ей',
                'pre' => $stem.'и',
            ];
        }

        // -я (Наталья, Дарья, Олеся)
        if ($last1 === 'я') {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'и',
                'dat' => $stem.'е',
                'acc' => $stem.'ю',
                'ins' => $stem.'ей',
                'pre' => $stem.'е',
            ];
        }

        // -а (Анна, Елена, Ольга, Светлана)
        if ($last1 === 'а') {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');
            $prev = mb_substr(mb_strtolower($stem, 'UTF-8'), -1, 1, 'UTF-8');
            $gen = in_array($prev, ['г', 'к', 'х', 'ж', 'ш', 'щ', 'ч'], true) ? 'и' : 'ы';
            $ins = in_array($prev, ['ж', 'ш', 'щ', 'ч', 'ц'], true) ? 'ей' : 'ой';

            return [
                'nom' => $word,
                'gen' => $stem.$gen,
                'dat' => $stem.'е',
                'acc' => $stem.'у',
                'ins' => $stem.$ins,
                'pre' => $stem.'е',
            ];
        }

        // Female -ь
        if ($gender === 'f' && $last1 === 'ь') {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'и',
                'dat' => $stem.'и',
                'acc' => $word,
                'ins' => $word.'ю',
                'pre' => $stem.'и',
            ];
        }

        // Indeclinable vowels
        if (in_array($last1, ['о', 'е', 'и', 'у', 'ю', 'ы', 'э'], true)) {
            return $this->unchanged($word);
        }

        if ($gender === 'f') {
            return $this->unchanged($word);
        }

        // Male consonant stem (Иван, Александр, Владимир, Олег, Максим, Артём)
        $ins = in_array($last1, ['ж', 'ш', 'щ', 'ч', 'ц'], true) ? 'ем' : 'ом';

        return [
            'nom' => $word,
            'gen' => $word.'а',
            'dat' => $word.'у',
            'acc' => $word.'а',
            'ins' => $word.$ins,
            'pre' => $word.'е',
        ];
    }

    /**
     * @return array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string}
     */
    private function inflectPatronymic(string $word, string $gender): array
    {
        $lower = mb_strtolower($word, 'UTF-8');
        $len = mb_strlen($word, 'UTF-8');
        if ($len < 3) {
            return $this->unchanged($word);
        }

        if (str_ends_with($lower, 'вич') || str_ends_with($lower, 'ич')) {
            return [
                'nom' => $word,
                'gen' => $word.'а',
                'dat' => $word.'у',
                'acc' => $word.'а',
                'ins' => $word.'ем',
                'pre' => $word.'е',
            ];
        }

        if (str_ends_with($lower, 'вна') || str_ends_with($lower, 'чна')) {
            $stem = mb_substr($word, 0, $len - 1, 'UTF-8');

            return [
                'nom' => $word,
                'gen' => $stem.'ы',
                'dat' => $stem.'е',
                'acc' => $stem.'у',
                'ins' => $stem.'ой',
                'pre' => $stem.'е',
            ];
        }

        return $this->inflectFirstName($word, $gender);
    }

    /**
     * @return array{nom: string, gen: string, dat: string, acc: string, ins: string, pre: string}
     */
    private function unchanged(string $word): array
    {
        return [
            'nom' => $word,
            'gen' => $word,
            'dat' => $word,
            'acc' => $word,
            'ins' => $word,
            'pre' => $word,
        ];
    }

    private function normalizeWhitespace(string $value): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($value));

        return is_string($normalized) ? $normalized : trim($value);
    }
}
