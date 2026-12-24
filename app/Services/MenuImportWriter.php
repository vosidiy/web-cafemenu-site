<?php

namespace App\Services;

use App\Models\CategoryModel;
use CodeIgniter\Database\BaseBuilder;
use Config\Database;
use DomainException;
use Throwable;

class MenuImportWriter
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly CafeLanguageService $cafeLanguages = new CafeLanguageService(),
        private readonly CategoryModel $categories = new CategoryModel(),
        private readonly CafeService $cafeService = new CafeService(),
        private readonly AdminUiTextCatalogService $adminTexts = new AdminUiTextCatalogService(),
    ) {
    }

    public function loadItems(int $cafeId, array $ids, bool $lock = false): array
    {
        $items = [];
        $ids = array_unique($ids);
        sort($ids, SORT_REGULAR);
        foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
            $query = Database::connect()->table('menu_items')
                ->select('id, category_id, price, image_path, sort_order')
                ->where('cafe_id', $cafeId)
                ->whereIn('id', $chunk)
                ->orderBy('id');
            foreach ($this->readRows($query, $lock) as $item) {
                $items[(int) $item['id']] = [
                    'category_id' => $item['category_id'] === null ? null : (int) $item['category_id'],
                    'price' => number_format((float) $item['price'], 2, '.', ''),
                    'image_path' => $item['image_path'],
                    'sort_order' => (int) $item['sort_order'],
                ];
            }
        }

        return $items;
    }

    public function loadTranslations(array $itemIds, array $languages, bool $lock = false): array
    {
        $translations = [];
        foreach (array_chunk($itemIds, self::BATCH_SIZE) as $chunk) {
            $query = Database::connect()->table('menu_item_translations')
                ->select('id, menu_item_id, language_code, name, description')
                ->whereIn('menu_item_id', $chunk)
                ->whereIn('language_code', $languages)
                ->orderBy('menu_item_id')
                ->orderBy('language_code');
            foreach ($this->readRows($query, $lock) as $row) {
                $translations[(int) $row['menu_item_id']][$row['language_code']] = [
                    'id' => (int) $row['id'],
                    'name' => $row['name'],
                    'description' => $row['description'],
                ];
            }
        }

        return $translations;
    }

    public function confirm(array $cafe, array $preview, array $assignments): array
    {
        $db = Database::connect();
        if (! $db->transBegin()) {
            throw $this->error('save_failed');
        }

        try {
            $cafeId = (int) $cafe['id'];
            // Settings also write the cafe row before changing its languages.
            $cafeQuery = $db->table('cafes')->select('id')->where('id', $cafeId)->where('username', $cafe['username']);
            if ($this->readRows($cafeQuery, true) === []) {
                throw $this->error('stale_preview');
            }

            $languages = $preview['languages'];
            $rows = $preview['rows'];
            $sourceIds = array_filter(array_column($rows, 'source_id'));
            $current = $this->loadItems($cafeId, $sourceIds, true);
            $translations = $this->loadTranslations(array_keys($current), $languages, true);
            if ($languages !== $this->cafeLanguages->getLanguageCodesByCafe($cafeId)) {
                throw $this->error('stale_preview');
            }
            $categories = $this->resolveCategories($cafeId, $preview, $assignments);

            $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
            $newItems = [];
            $itemUpdates = [];
            $newTranslations = [];
            $translationUpdates = [];
            foreach ($rows as $row) {
                $id = $row['source_id'];
                $before = $row['before'];
                if (($current[$id] ?? null) !== $before) {
                    throw $this->error('stale_preview');
                }

                $payload = $row['payload'];
                if ($row['group'] !== null) {
                    $payload['category_id'] = $categories[$row['group']];
                }

                if ($before === null) {
                    $newItems[] = [
                        'data' => ['cafe_id' => $cafeId, 'is_available' => 1] + $payload,
                        'translations' => $row['translations'],
                    ];
                    $counts['created']++;
                    continue;
                }

                $basePatch = $this->changedFields($before, $payload);
                if ($basePatch !== []) {
                    $itemUpdates[implode(',', array_keys($basePatch))][] = ['id' => $id, 'cafe_id' => $cafeId] + $basePatch;
                }

                foreach ($row['translation_changes'] as $code => $change) {
                    $original = $change['before'];
                    if (($translations[$id][$code] ?? null) !== $original) {
                        throw $this->error('stale_preview');
                    }
                    if ($original === null) {
                        $newTranslations[] = ['menu_item_id' => $id, 'language_code' => $code] + $change['after'];
                        continue;
                    }
                    $patch = $this->changedFields($original, $change['after']);
                    $translationUpdates[implode(',', array_keys($patch))][] = [
                        'id' => $original['id'],
                        'menu_item_id' => $id,
                    ] + $patch;
                }

                $counts[$basePatch !== [] || $row['translation_changes'] !== [] ? 'updated' : 'unchanged']++;
            }

            foreach ($itemUpdates as $updates) {
                if ($db->table('menu_items')->updateBatch($updates, ['id', 'cafe_id'], self::BATCH_SIZE) === false) {
                    throw $this->error('save_failed');
                }
            }
            foreach ($newItems as $item) {
                if (! $db->table('menu_items')->insert($item['data'])) {
                    throw $this->error('save_failed');
                }
                $itemId = (int) $db->insertID();
                foreach ($item['translations'] as $code => $translation) {
                    $newTranslations[] = ['menu_item_id' => $itemId, 'language_code' => $code] + $translation;
                }
            }
            foreach ($translationUpdates as $updates) {
                if ($db->table('menu_item_translations')->updateBatch($updates, ['id', 'menu_item_id'], self::BATCH_SIZE) === false) {
                    throw $this->error('save_failed');
                }
            }
            if ($newTranslations !== [] && $db->table('menu_item_translations')
                ->insertBatch($newTranslations, null, self::BATCH_SIZE) === false) {
                throw $this->error('save_failed');
            }

            if ($counts['created'] > 0 || $counts['updated'] > 0) {
                $this->cafeService->touchMenuUpdatedAt($cafeId);
            }
            if (! $db->transStatus() || ! $db->transCommit()) {
                throw $this->error('save_failed');
            }

            return $counts;
        } catch (Throwable $exception) {
            $db->transRollback();
            if ($exception instanceof DomainException) {
                throw $exception;
            }

            log_message('error', 'Menu import failed: {message}', ['message' => $exception->getMessage()]);
            throw $this->error('save_failed');
        }
    }

    private function resolveCategories(int $cafeId, array $preview, array $assignments): array
    {
        if ($preview['groups'] === []) {
            return [];
        }

        $current = array_column($this->categories->getByCafe($cafeId), null, 'id');
        $resolved = [];
        foreach ($preview['groups'] as $index => $group) {
            $selection = $assignments[$index] ?? $group['category_id'];
            if ($selection === null || $selection === '') {
                $resolved[$index] = null;
                continue;
            }
            if ((! is_string($selection) && ! is_int($selection))
                || ! isset($preview['categories'][$selection], $current[$selection])) {
                throw $this->error('stale_preview');
            }
            $resolved[$index] = (int) $selection;
        }

        return $resolved;
    }

    private function changedFields(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $field => $value) {
            if ($before[$field] !== $value) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    private function readRows(BaseBuilder $query, bool $lock): array
    {
        $db = Database::connect();
        if ($lock && $db->getPlatform() === 'MySQLi') {
            return $db->query($query->getCompiledSelect() . ' FOR UPDATE')->getResultArray();
        }

        return $query->get()->getResultArray();
    }

    private function error(string $key): DomainException
    {
        return new DomainException($this->adminTexts->translate('import_json_' . $key));
    }
}
