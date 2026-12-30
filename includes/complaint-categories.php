<?php
declare(strict_types=1);

/**
 * Shared complaint category classification helpers for SmartCity Tiruppur.
 *
 * Keeps the 9 citizen-facing common categories and active "Other" category
 * filtering/sorting synchronized across public intake and internal bridges.
 */

/**
 * Returns the 9 preferred common complaint categories in exact citizen-facing order.
 *
 * @return array<int, array{0:int, 1:string}>
 */
function complaint_preferred_categories(): array
{
    return [
        [215, 'Garbage'],
        [236, 'Request for Cleaning of Drainage'],
        [11, 'UGD - Cleaning of Drainage'],
        [204, 'Dog - Catching'],
        [21, 'Non illumination of Street Light'],
        [56, 'Water Supply Wastage due to Broken/Damaged Pipeline'],
        [90, 'Removal of Temporary Encroachment'],
        [205, 'Door to Door collection'],
        [115, 'Maintenance/Repairs Of Roads'],
    ];
}

/**
 * Normalizes a category name for deterministic matching and duplicate detection.
 */
function complaint_category_normalize(string $name): string
{
    return strtolower((string)preg_replace('/[^a-z0-9]+/i', '', $name));
}

/**
 * Returns true if a category name contains meaningful characters (not empty/dash-only).
 */
function complaint_category_is_meaningful(string $name): bool
{
    return preg_match('/[^\s\p{Z}\p{Pd}\x{2212}]/u', $name) === 1;
}

/**
 * Splits active category rows into SmartCity's common categories and sorted other categories.
 *
 * @param array<int, array<string, mixed>> $categoryOptions
 * @param callable|null $missingLogger Receives a warning message when a preferred category is missing/ambiguous.
 * @return array{
 *   common: array<int, array<string, mixed>>,
 *   other: array<int, array<string, mixed>>,
 *   main_ids: array<int, bool>,
 *   other_ids: array<int, bool>,
 *   name_counts: array<string, int>
 * }
 */
function complaint_category_split(array $categoryOptions, ?callable $missingLogger = null): array
{
    $preferredCategories = complaint_preferred_categories();
    $mainCategories = [];
    $mainCategoryIds = [];

    foreach ($preferredCategories as [$expectedId, $expectedName]) {
        $expectedKey = complaint_category_normalize((string)$expectedName);
        $matches = array_values(array_filter($categoryOptions, static function ($item) use ($expectedKey): bool {
            return complaint_category_normalize((string)($item['category_name'] ?? '')) === $expectedKey;
        }));
        $selected = null;
        foreach ($matches as $item) {
            if ((int)($item['id'] ?? 0) === (int)$expectedId) {
                $selected = $item;
                break;
            }
        }
        if ($selected === null && count($matches) === 1) {
            $selected = $matches[0];
        }
        if ($selected !== null) {
            $mainCategories[] = $selected;
            $mainCategoryIds[(int)$selected['id']] = true;
        } elseif ($missingLogger !== null) {
            $missingLogger('Preferred complaint category missing or ambiguous: ' . $expectedName);
        }
    }

    $remainingCategories = array_values(array_filter($categoryOptions, static function ($item) use ($mainCategoryIds): bool {
        $id = (int)($item['id'] ?? 0);
        $name = (string)($item['category_name'] ?? '');
        return !isset($mainCategoryIds[$id]) && complaint_category_is_meaningful($name);
    }));

    usort($remainingCategories, static function ($a, $b): int {
        return strcasecmp((string)($a['category_name'] ?? ''), (string)($b['category_name'] ?? ''))
            ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
    });

    $categoryNameCounts = [];
    foreach ($categoryOptions as $item) {
        $key = complaint_category_normalize((string)($item['category_name'] ?? ''));
        $categoryNameCounts[$key] = ($categoryNameCounts[$key] ?? 0) + 1;
    }

    $remainingCategoryIds = array_fill_keys(
        array_map(static fn($item): int => (int)($item['id'] ?? 0), $remainingCategories),
        true
    );

    return [
        'common' => $mainCategories,
        'other' => $remainingCategories,
        'main_ids' => $mainCategoryIds,
        'other_ids' => $remainingCategoryIds,
        'name_counts' => $categoryNameCounts,
    ];
}
