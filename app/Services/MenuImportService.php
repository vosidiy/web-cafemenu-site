<?php

namespace App\Services;

use App\Models\CategoryModel;
use App\Models\CategoryTranslationModel;
use App\Models\MenuItemModel;
use DomainException;
use JsonException;
use stdClass;

class MenuImportService
{
    public const PREVIEW_VERSION = 2;

    public function __construct(
        private readonly CategoryModel $categories = new CategoryModel(),
        private readonly CategoryTranslationModel $categoryTranslations = new CategoryTranslationModel(),
        private readonly MenuItemModel $items = new MenuItemModel(),
        private readonly CafeLanguageService $cafeLanguages = new CafeLanguageService(),
        private readonly AdminUiTextCatalogService $adminTexts = new AdminUiTextCatalogService(),
        private readonly MenuImportWriter $writer = new MenuImportWriter(),
    ) {
    }

    public function preview(array $cafe, string $json): array
    {
        $preview = [
            'version' => self::PREVIEW_VERSION,
            'rows' => [],
            'groups' => [],
            'categories' => [],
            'languages' => [],
            'errors' => [],
        ];

        try {
            $items = json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            $preview['errors'][] = $this->text('invalid_json');
            return $preview;
        }

        if (! is_array($items) || $items === []) {
            $preview['errors'][] = $this->text('empty_array');
            return $preview;
        }

        $sourceIds = [];
        foreach ($items as $index => $item) {
            if (! $item instanceof stdClass) {
                $preview['errors'][] = '#' . ($index + 1) . ' — ' . $this->text('invalid_item');
                continue;
            }
            $id = $item->id ?? null;
            if ($id === null) {
                continue;
            }
            $sourceId = is_int($id) || is_string($id)
                ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($sourceId === false) {
                $preview['errors'][] = '#' . ($index + 1) . ' — ' . $this->text('invalid_id');
                continue;
            }
            $sourceIds[$index] = $sourceId;
        }
        if ($preview['errors'] !== []) {
            return $preview;
        }

        $cafeId = (int) $cafe['id'];
        $languages = $this->cafeLanguages->getLanguageCodesByCafe($cafeId);
        $defaultLanguage = $languages[0];
        $preview['languages'] = $languages;
        $currentItems = $this->writer->loadItems($cafeId, $sourceIds);
        $storedTranslations = $this->writer->loadTranslations(array_keys($currentItems), $languages);

        $categoryNames = [];
        foreach ($this->categories->getByCafe($cafeId) as $category) {
            $preview['categories'][(int) $category['id']] = [
                'name' => (string) ($category['name'] ?? ''),
                'is_active' => (bool) $category['is_active'],
            ];
        }

        foreach ($this->categoryTranslations->getByCategoryIds(array_keys($preview['categories'])) as $translation) {
            $id = (int) $translation['category_id'];
            $name = trim($translation['name']);
            if ($name === '') {
                continue;
            }
            $categoryNames[$this->nameKey($name)][$id] = $id;
            if ($preview['categories'][$id]['name'] === '') {
                $preview['categories'][$id]['name'] = $name;
            }
        }

        $existingNames = [];
        if (count($currentItems) < count($items)) {
            foreach ($this->items->getByCafe($cafeId) as $existingItem) {
                $existingNames[$this->nameKey((string) ($existingItem['name'] ?? ''))] = true;
            }
        }

        $groupIndexes = [];
        $seen = [];
        foreach ($items as $index => $item) {
            $number = $index + 1;
            $sourceId = $sourceIds[$index] ?? null;
            $before = $sourceId === null ? null : ($currentItems[$sourceId] ?? null);
            if ($before !== null && isset($seen[$sourceId])) {
                $preview['errors'][] = '#' . $number . ' — ' . $this->text('update_duplicate_id', ['id' => $sourceId]);
                continue;
            }
            if ($before !== null) {
                $seen[$sourceId] = true;
            }

            $group = null;
            $warnings = [];
            $payload = $before ?? ['category_id' => null];
            $fieldStatus = [
                'price' => $before !== null,
                'image_path' => ($before['image_path'] ?? null) !== null,
                'sort_order' => $before !== null,
                'translations' => [],
            ];
            if ($before === null || property_exists($item, 'category_name')) {
                $sourceName = is_string($item->category_name ?? null) ? trim($item->category_name) : '';
                $nameKey = $this->nameKey($sourceName);
                $matches = $categoryNames[$nameKey] ?? [];
                $currentCategory = $before['category_id'] ?? null;
                $categoryId = $matches[$currentCategory] ?? (count($matches) === 1 ? reset($matches) : null);
                $groupKey = serialize([$nameKey, $categoryId]);
                if (! isset($groupIndexes[$groupKey])) {
                    $groupIndexes[$groupKey] = count($preview['groups']);
                    $preview['groups'][] = [
                        'source_name' => $sourceName,
                        'category_id' => $categoryId,
                        'count' => 0,
                    ];
                }
                $group = $groupIndexes[$groupKey];
                $preview['groups'][$group]['count']++;
                $payload['category_id'] = $categoryId;

                if ($categoryId === null && isset($item->category_name)) {
                    $warnings[] = $this->text('category_unmatched');
                } elseif ($categoryId !== null && ! $preview['categories'][$categoryId]['is_active']) {
                    $warnings[] = $this->text('category_inactive');
                }
            }

            if ($before === null || property_exists($item, 'price')) {
                $fieldStatus['price'] = false;
                $payload['price'] = $this->normalizePrice($item->price ?? null, $warnings, $fieldStatus['price']);
            }
            if ($before === null || property_exists($item, 'image_path')) {
                $fieldStatus['image_path'] = false;
                $payload['image_path'] = $this->normalizeImagePath($item->image_path ?? null, $cafe['username'], $warnings, $fieldStatus['image_path']);
            }
            if ($before === null || property_exists($item, 'sort_order')) {
                $fieldStatus['sort_order'] = false;
                $payload['sort_order'] = $this->normalizeSortOrder($item->sort_order ?? null, $warnings, $fieldStatus['sort_order']);
            }

            $translationChanges = [];
            if ($before === null) {
                $translations = $this->normalizeTranslations(
                    $item->translations ?? null,
                    $languages,
                    $warnings,
                    $fieldStatus['translations'],
                );
                if ($translations === []) {
                    $preview['errors'][] = '#' . $number . ' — ' . $this->text('invalid_name');
                } else {
                    $itemName = $this->nameKey($translations[$defaultLanguage]['name']);
                    if (isset($existingNames[$itemName])) {
                        $warnings[] = $this->text('duplicate_name');
                    }
                    $existingNames[$itemName] = true;
                }
            } else {
                $translations = $storedTranslations[$sourceId] ?? [];
                $translationChanges = $this->translationChanges(
                    $item->translations ?? null,
                    $translations,
                    $languages,
                    $number,
                    $preview['errors'],
                    $warnings,
                );
                foreach ($translationChanges as $code => $change) {
                    $translations[$code] = $change['after'];
                }
                foreach ($translations as $code => $translation) {
                    $fieldStatus['translations'][$code] = [
                        'name' => true,
                        'description' => ! in_array($translation['description'], [null, ''], true),
                    ];
                }
            }

            $preview['rows'][] = [
                'number' => $number,
                'source_id' => $sourceId,
                'before' => $before,
                'group' => $group,
                'payload' => $payload,
                'translations' => $translations,
                'translation_changes' => $translationChanges,
                'field_status' => $fieldStatus,
                'warnings' => $warnings,
            ];
        }

        return $preview;
    }

    public function confirm(array $cafe, array $preview, array $assignments): array
    {
        if (($preview['version'] ?? null) !== self::PREVIEW_VERSION || $preview['errors'] !== [] || $preview['rows'] === []) {
            throw new DomainException($this->text('stale_preview'));
        }

        return $this->writer->confirm($cafe, $preview, $assignments);
    }

    private function normalizeTranslations(mixed $value, array $languages, array &$warnings, array &$fieldStatus): array
    {
        if (! $value instanceof stdClass) {
            return [];
        }

        $source = [];
        foreach (get_object_vars($value) as $language => $translation) {
            $language = strtolower(trim((string) $language));
            $name = $translation instanceof stdClass && is_string($translation->name ?? null)
                ? trim($translation->name)
                : '';

            if ($language === '' || mb_strlen($name) < 2 || mb_strlen($name) > 150 || isset($source[$language])) {
                $warnings[] = $this->text('translation_ignored', ['language' => $language]);
                continue;
            }

            $description = $translation->description ?? null;
            if ($description !== null && (! is_string($description) || strlen($description) > 65535)) {
                $description = null;
                $warnings[] = $this->text('description_ignored', ['language' => $language]);
            }
            $source[$language] = [
                'name' => $name,
                'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
            ];
            $fieldStatus[$language] = [
                'name' => true,
                'description' => $source[$language]['description'] !== null,
            ];

            if (! in_array($language, $languages, true)) {
                $warnings[] = $this->text('disabled_language', ['language' => $language]);
            }
        }

        if ($source === []) {
            return [];
        }

        $defaultLanguage = $languages[0];
        if (! isset($source[$defaultLanguage])) {
            $firstLanguage = array_key_first($source);
            $source[$defaultLanguage] = $source[$firstLanguage];
            $warnings[] = $this->text('default_copied', [
                'source' => $firstLanguage,
                'target' => $defaultLanguage,
            ]);
        }

        return array_intersect_key($source, array_flip($languages));
    }

    private function translationChanges(
        mixed $value,
        array $stored,
        array $languages,
        int $number,
        array &$errors,
        array &$warnings,
    ): array {
        if ($value === null) {
            return [];
        }
        if (! $value instanceof stdClass) {
            $errors[] = '#' . $number . ' — ' . $this->text('update_invalid_translations');
            return [];
        }

        $changes = [];
        $seen = [];
        foreach (get_object_vars($value) as $code => $translation) {
            $code = strtolower(trim((string) $code));
            if (! in_array($code, $languages, true)) {
                $warnings[] = $this->text('disabled_language', ['language' => $code]);
                continue;
            }

            if (isset($seen[$code])) {
                $errors[] = '#' . $number . ' — ' . $this->text('update_duplicate_language', ['language' => $code]);
                continue;
            }
            $seen[$code] = true;
            if ($translation === null) {
                continue;
            }
            if (! $translation instanceof stdClass) {
                $errors[] = '#' . $number . ' — ' . $this->text('update_invalid_translation', ['language' => $code]);
                continue;
            }

            $before = $stored[$code] ?? null;
            $after = [
                'name' => $before['name'] ?? '',
                'description' => $before['description'] ?? null,
            ];
            $original = $after;
            foreach (['name', 'description'] as $field) {
                if (! property_exists($translation, $field)) {
                    continue;
                }

                $input = $translation->{$field};
                if ($input === $after[$field]) {
                    continue;
                }
                if ($input === null || (is_string($input) && trim($input) === '')) {
                    if ($field === 'description' && ! in_array($after[$field], [null, ''], true)) {
                        $after[$field] = null;
                    }
                    continue;
                }

                if (! is_string($input)) {
                    $errors[] = '#' . $number . ' — ' . $this->text('update_invalid_' . $field, ['language' => $code]);
                    continue;
                }

                $input = trim($input);
                if (($field === 'name' && (mb_strlen($input) < 2 || mb_strlen($input) > 150))
                    || ($field === 'description' && strlen($input) > 65535)) {
                    $errors[] = '#' . $number . ' — ' . $this->text('update_invalid_' . $field, ['language' => $code]);
                    continue;
                }
                $after[$field] = $input;
            }

            if ($after === $original) {
                continue;
            }
            if ($before === null && $after['name'] === '') {
                $errors[] = '#' . $number . ' — ' . $this->text('update_invalid_name', ['language' => $code]);
                continue;
            }

            $changes[$code] = ['before' => $before, 'after' => $after];
        }

        return $changes;
    }

    private function normalizePrice(mixed $value, array &$warnings, bool &$accepted): string
    {
        if (is_numeric($value)) {
            $price = (float) $value;
            $rounded = round($price, 2);
            if (is_finite($price) && $rounded >= 0.01 && $rounded <= 99999999.99) {
                if ($rounded !== $price) {
                    $warnings[] = $this->text('price_rounded');
                } else {
                    $accepted = true;
                }
                return number_format($rounded, 2, '.', '');
            }
        }

        $warnings[] = $this->text('price_default');
        return '1.00';
    }

    private function normalizeSortOrder(mixed $value, array &$warnings, bool &$accepted): int
    {
        if ($value === null) {
            return 100;
        }

        $order = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]])
            : false;
        if ($order !== false) {
            $accepted = true;
            return $order;
        }

        $warnings[] = $this->text('sort_default');
        return 100;
    }

    private function normalizeImagePath(mixed $value, string $username, array &$warnings, bool &$accepted): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $prefix = 'uploads/' . $username . '/';
        $filename = is_string($value) && str_starts_with($value, $prefix) ? substr($value, strlen($prefix)) : '';
        if ($filename === '' || mb_strlen($value) > 255
            || strpbrk($filename, '/\\?#%') !== false
            || preg_match('/[\x00-\x1F\x7F]/', $filename)
            || ! in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'svg'], true)) {
            $warnings[] = $this->text('image_invalid');
            return null;
        }

        $directory = FCPATH . rtrim($prefix, '/');
        $file = FCPATH . $value;
        if (is_link($directory) || is_link($file) || (file_exists($file) && ! is_file($file))) {
            $warnings[] = $this->text('image_invalid');
            return null;
        }
        if (! is_file($file)) {
            $warnings[] = $this->text('image_missing');
        } else {
            $accepted = true;
        }

        return $value;
    }

    private function nameKey(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }

    private function text(string $key, array $replacements = []): string
    {
        return $this->adminTexts->translate('import_json_' . $key, null, $replacements);
    }
}
