<?php

namespace App\Services;

use App\Models\CategoryModel;
use App\Models\CategoryTranslationModel;
use App\Models\MenuItemModel;
use App\Models\MenuItemTranslationModel;

class MenuExportService
{
    public function __construct(
        private readonly MenuItemModel $items = new MenuItemModel(),
        private readonly MenuItemTranslationModel $translations = new MenuItemTranslationModel(),
        private readonly CategoryTranslationModel $categoryTranslations = new CategoryTranslationModel(),
        private readonly CafeLanguageService $cafeLanguages = new CafeLanguageService(),
        private readonly CategoryModel $categories = new CategoryModel(),
    ) {
    }

    public function build(int $cafeId): array
    {
        $languages = $this->cafeLanguages->getLanguageCodesByCafe($cafeId);
        $items = $this->items->getByCafe($cafeId);
        $categoryNames = $this->categoryTranslations->getNamesByCafeAndLanguage($cafeId, $languages[0]);

        $missingCategories = [];
        foreach ($items as $item) {
            $categoryId = $item['category_id'];
            if ($categoryId !== null && trim($categoryNames[$categoryId] ?? '') === '') {
                $missingCategories[(int) $categoryId] = '#' . $categoryId;
            }
        }
        if ($missingCategories !== []) {
            $ownedCategories = array_column($this->categories->getByCafe($cafeId), null, 'id');
            $missingOwnedIds = array_keys(array_intersect_key($missingCategories, $ownedCategories));
            $fallbacks = $this->categoryTranslations->getByCategoryIds($missingOwnedIds);
            foreach ($fallbacks as $translation) {
                $categoryId = (int) $translation['category_id'];
                if ($missingCategories[$categoryId] === '#' . $categoryId && trim($translation['name']) !== '') {
                    $missingCategories[$categoryId] .= ' — ' . $translation['name'];
                }
            }

            return ['items' => null, 'missing_categories' => $missingCategories, 'default_language' => $languages[0]];
        }

        $translations = [];
        foreach (array_chunk(array_column($items, 'id'), 100) as $ids) {
            foreach ($this->translations->getByMenuItemIds($ids, $languages) as $row) {
                $translations[(int) $row['menu_item_id']][$row['language_code']] = $row;
            }
        }

        $export = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $itemTranslations = [];
            foreach ($languages as $code) {
                $translation = $translations[$id][$code] ?? [];
                $itemTranslations[$code] = [
                    'name' => $translation['name'] ?? '',
                    'description' => $translation['description'] ?? '',
                ];
            }

            $export[] = [
                'id' => $id,
                'category_name' => $categoryNames[$item['category_id']] ?? null,
                'price' => (float) $item['price'],
                'image_path' => $item['image_path'],
                'sort_order' => (int) $item['sort_order'],
                'translations' => $itemTranslations,
            ];
        }

        return ['items' => $export, 'missing_categories' => [], 'default_language' => $languages[0]];
    }
}
